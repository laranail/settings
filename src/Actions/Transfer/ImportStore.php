<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Actions\Transfer;

use Simtabi\Laranail\Settings\Data\Actor;
use Simtabi\Laranail\Settings\Data\Record;
use Simtabi\Laranail\Settings\Data\Subject;
use Simtabi\Laranail\Settings\Stores\Store;
use Simtabi\Laranail\Settings\Data\Category;
use Simtabi\Laranail\Settings\Data\OwnerRef;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Settings\Enums\ExportMode;
use Simtabi\Laranail\Settings\Data\CategorySlug;
use Simtabi\Laranail\Settings\Data\SettingWrite;
use Simtabi\Laranail\Settings\Enums\AuditAction;
use Simtabi\Laranail\Settings\Actions\SetSetting;
use Simtabi\Laranail\Settings\Data\ChangeRequest;
use Simtabi\Laranail\Settings\Data\SettingTarget;
use Simtabi\Laranail\Settings\Enums\AuditOutcome;
use Simtabi\Laranail\Settings\Actions\LockSetting;
use Simtabi\Laranail\Settings\Support\ValueEncoder;
use Simtabi\Laranail\Settings\Models\SettingCategory;
use Simtabi\Laranail\Settings\Data\Transfer\ImportReport;
use Simtabi\Laranail\Settings\Data\Transfer\ImportRequest;
use Simtabi\Laranail\Settings\Services\Access\AccessGuard;
use Simtabi\Laranail\Settings\Exceptions\SettingsException;
use Simtabi\Laranail\Settings\Data\Transfer\ExportedSetting;
use Simtabi\Laranail\Settings\Services\Values\ValuePipeline;
use Simtabi\Laranail\Settings\Data\Transfer\ExportedCategory;
use Simtabi\Laranail\Settings\Services\Definitions\Definitions;
use Simtabi\Laranail\Settings\Services\Transfer\StoreSnapshots;
use Simtabi\Laranail\Settings\Actions\Categories\CreateCategory;

/**
 * Import an export or importer document in one transaction, as a dry run unless the request
 * applies it. Locks and system categories in the document apply only to a trusted import.
 */
final readonly class ImportStore
{
    public function __construct(
        private AccessGuard $access,
        private StoreSnapshots $snapshots,
        private ValuePipeline $pipeline,
        private ValueEncoder $encoder,
        private SetSetting $set,
        private LockSetting $lock,
        private CreateCategory $createCategory,
        private Definitions $definitions,
    ) {}

    public function handle(ImportRequest $request, ?Actor $actor = null): ImportReport
    {
        $store = $request->store;
        $subject = new Subject($store->name);

        $this->access->authorize($actor, Ability::Import, $subject);

        $current = $this->snapshots->export($store, ExportMode::Ciphertext, $actor)->settingsByIdentity();
        $existingCategories = array_map(static fn (Category $category): string => $category->slug->value, $this->categories($store));
        $plan = $this->plan($request, $current);
        $categories = $this->categoriesToCreate($request->document->categories, $existingCategories);

        if (! $request->apply) {
            return new ImportReport(false, $plan['created'], $plan['updated'], $plan['unchanged'], $plan['skipped'], array_map(static fn (ExportedCategory $category): string => $category->slug->value, $categories));
        }

        $this->authorizeDecryption($store, $plan['write'], $request->reason, $actor);

        return $store->transaction(function () use ($request, $store, $subject, $actor, $plan, $categories): ImportReport {
            foreach ($categories as $category) {
                $this->createCategory->handle($store, $category->toNewCategory($request->trusted), $actor);
            }

            $proposed = [];

            foreach ($plan['write'] as $setting) {
                $target = $this->target($store, $setting, $request->reason);
                $value = $this->pipeline->fromRecord(new Record(
                    $setting->scope,
                    $setting->key,
                    $setting->locale,
                    $setting->ciphertext ?? $this->encoder->encode($setting->key, $setting->value),
                    $setting->type,
                    $setting->ciphertext !== null,
                ), $target->definition);
                $change = $this->set->handle(new SettingWrite($target, $value), $actor);

                if ($change instanceof ChangeRequest) {
                    $proposed[] = $change->id;
                } elseif ($request->trusted && $setting->locked) {
                    $this->lock->handle($target, $actor);
                }
            }

            $this->access->auditor()->record(AuditAction::Import, AuditOutcome::Allowed, $subject, $actor, $request->reason, meta: [
                'created'    => count($plan['created']),
                'updated'    => count($plan['updated']),
                'skipped'    => count($plan['skipped']),
                'categories' => count($categories),
                'trusted'    => $request->trusted,
                'source'     => $request->document->source,
            ]);

            return new ImportReport(true, $plan['created'], $plan['updated'], $plan['unchanged'], $plan['skipped'], array_map(static fn (ExportedCategory $category): string => $category->slug->value, $categories), $proposed);
        });
    }

    /**
     * What each setting of the document would do.
     *
     * @param array<string, ExportedSetting> $current
     *
     * @return array{created: list<string>, updated: list<string>, unchanged: list<string>, skipped: array<string, string>, write: list<ExportedSetting>}
     */
    private function plan(ImportRequest $request, array $current): array
    {
        $plan = ['created' => [], 'updated' => [], 'unchanged' => [], 'skipped' => [], 'write' => []];
        $store = $request->store;

        foreach ($request->document->settings as $setting) {
            $identity = $setting->identity();
            $owner = $setting->scope->owner();

            $skip = match (true) {
                $setting->redacted                                             => 'the export left its value out (encrypted or sensitive); export it with --with-secrets or --decrypt, as someone who may view it',
                ! $setting->hasValue                                           => 'it has no value (a lock without a value)',
                $owner instanceof OwnerRef && ! $store->accepts($owner->alias) => sprintf('store [%s] does not accept owner alias [%s]', $store->name, $owner->alias),
                ! $owner instanceof OwnerRef && $store->isDedicated()          => sprintf('store [%s] is dedicated and holds no global values', $store->name),
                default                                                        => null,
            };

            if ($skip !== null) {
                $plan['skipped'][$identity] = $skip;

                continue;
            }

            $existing = $current[$identity] ?? null;

            if ($existing instanceof ExportedSetting && ! $existing->redacted && StoreSnapshots::same($existing, $setting)) {
                $plan['unchanged'][] = $identity;

                continue;
            }

            $plan[$existing instanceof ExportedSetting ? 'updated' : 'created'][] = $identity;
            $plan['write'][] = $setting;
        }

        return $plan;
    }

    /**
     * Ciphertext is decrypted on the way in. Into an encrypted setting it stays secret; anywhere
     * else it becomes readable, so the actor must be allowed to see it there.
     *
     * @param list<ExportedSetting> $settings
     */
    private function authorizeDecryption(Store $store, array $settings, ?string $reason, ?Actor $actor): void
    {
        foreach ($settings as $setting) {
            if ($setting->ciphertext === null) {
                continue;
            }

            $target = $this->target($store, $setting, $reason);

            if ($target->definition?->encrypted !== true) {
                $this->access->authorize($actor, Ability::ViewSensitive, $target->subject());
            }
        }
    }

    /**
     * The categories the store lacks, parents before children.
     *
     * @param list<ExportedCategory> $incoming
     * @param list<string> $existing slugs
     *
     * @return list<ExportedCategory>
     */
    private function categoriesToCreate(array $incoming, array $existing): array
    {
        $known = array_fill_keys($existing, true);
        $pending = array_values(array_filter($incoming, static fn (ExportedCategory $category): bool => ! isset($known[$category->slug->value])));
        $ordered = [];

        while ($pending !== []) {
            $ready = array_values(array_filter($pending, static fn (ExportedCategory $category): bool => ! $category->parent instanceof CategorySlug || isset($known[$category->parent->value])));

            // The parent is missing from the file, so create the child at the top level.
            $ready = $ready === [] ? [array_shift($pending)] : $ready;

            foreach ($ready as $category) {
                $known[$category->slug->value] = true;
                $ordered[] = $category->parent === null || isset($known[$category->parent->value]) ? $category : new ExportedCategory($category->slug, $category->title, null, $category->description, $category->icon, $category->sortOrder, $category->system, $category->titles);
            }

            $pending = array_values(array_filter($pending, static fn (ExportedCategory $category): bool => ! in_array($category, $ready, true)));
        }

        return $ordered;
    }

    private function target(Store $store, ExportedSetting $setting, ?string $reason): SettingTarget
    {
        try {
            $definition = $this->definitions->find($store, $setting->key);
        } catch (SettingsException) {
            $definition = null;
        }

        return new SettingTarget($store, $setting->key, $setting->locale, $setting->scope->owner(), $definition, $reason);
    }

    /**
     * The store's categories, from its database layer.
     *
     * @return list<Category>
     */
    private function categories(Store $store): array
    {
        $database = $store->requireDatabase('; categories are kept in the database.');

        return $database->attempt($store->name, static fn (): array => SettingCategory::listFor($database->connectionName(), $store->name));
    }
}
