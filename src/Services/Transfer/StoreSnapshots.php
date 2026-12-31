<?php

declare(strict_types=1);

namespace Simtabi\Laranail\Settings\Services\Transfer;

use Carbon\CarbonImmutable;
use Simtabi\Laranail\Settings\Data\Actor;
use Simtabi\Laranail\Settings\Data\Scope;
use Simtabi\Laranail\Settings\Data\Record;
use Simtabi\Laranail\Settings\Data\Subject;
use Simtabi\Laranail\Settings\Stores\Store;
use Simtabi\Laranail\Settings\Data\Category;
use Simtabi\Laranail\Settings\Enums\Ability;
use Simtabi\Laranail\Settings\Enums\ExportMode;
use Simtabi\Laranail\Settings\Support\ValueEncoder;
use Simtabi\Laranail\Settings\Models\SettingCategory;
use Simtabi\Laranail\Settings\Data\Transfer\StoreDiff;
use Simtabi\Laranail\Settings\Exceptions\DriverFailure;
use Simtabi\Laranail\Settings\Exceptions\StoreNotWritable;
use Simtabi\Laranail\Settings\Services\Access\AccessGuard;
use Simtabi\Laranail\Settings\Data\Transfer\ExportDocument;
use Simtabi\Laranail\Settings\Data\Transfer\ExportedSetting;
use Simtabi\Laranail\Settings\Support\LaravelValueEncrypter;
use Simtabi\Laranail\Settings\Data\Transfer\ExportedCategory;
use Simtabi\Laranail\Settings\Services\Definitions\Definitions;

/**
 * Exports a store's current-tenant rows to an {@see ExportDocument} and compares a store with one.
 */
final readonly class StoreSnapshots
{
    public function __construct(
        private LaravelValueEncrypter $encrypter,
        private ValueEncoder $encoder,
        private AccessGuard $access,
        private Definitions $definitions,
    ) {}

    /** Whether two exported settings hold the same value and lock. */
    public static function same(ExportedSetting $a, ExportedSetting $b): bool
    {
        if ($a->ciphertext !== null || $b->ciphertext !== null) {
            return $a->ciphertext === $b->ciphertext && $a->locked === $b->locked;
        }

        return $a->hasValue === $b->hasValue
            && json_encode($a->value, JSON_PRESERVE_ZERO_FRACTION) === json_encode($b->value, JSON_PRESERVE_ZERO_FRACTION)
            && $a->locked === $b->locked;
    }

    /** @throws StoreNotWritable when the store has no active database layer */
    public function export(Store $store, ExportMode $mode, ?Actor $actor = null): ExportDocument
    {
        $database = $store->requireDatabase('; exports read the database layer.');
        $records = $database->load($store->name, array_values(array_filter(array_map(Scope::fromString(...), $database->scopes($store->name)))));

        $settings = [];

        foreach ($records->all() as $record) {
            $settings[] = $this->setting($store, $record, $mode, $actor);
        }

        usort($settings, static fn (ExportedSetting $a, ExportedSetting $b): int => strcmp($a->identity(), $b->identity()));

        return new ExportDocument(
            $store->name->value,
            array_map(ExportedCategory::of(...), $this->categories($store)),
            $settings,
            $mode,
            CarbonImmutable::now()->toIso8601String(),
        );
    }

    /**
     * Write the store's export to a stream, the same bytes {@see export()} and
     * {@see ExportDocument::toJson()} produce, reading 500 rows at a time instead of holding the
     * store in memory.
     *
     * @param resource $stream
     *
     * @return array{settings: int, categories: int}
     *
     * @throws StoreNotWritable when the store has no active database layer
     */
    public function exportTo(Store $store, ExportMode $mode, $stream, ?Actor $actor = null): array
    {
        $database = $store->requireDatabase('; exports read the database layer.');
        $categories = array_map(ExportedCategory::of(...), $this->categories($store));
        $head = new ExportDocument($store->name->value, $categories, [], $mode, CarbonImmutable::now()->toIso8601String())->toJson();
        $empty = "[]\n}\n";

        if (! str_ends_with($head, $empty)) {
            throw new DriverFailure('The export document no longer ends with its settings list.');
        }

        $write = static function (string $bytes) use ($stream): void {
            if (fwrite($stream, $bytes) !== strlen($bytes)) {
                throw new DriverFailure('The export could not be written to its stream.');
            }
        };

        $write(substr($head, 0, -strlen($empty)));
        $written = 0;

        // Each entry as toJson() nests it: two levels in, so every line gains eight spaces.
        $database->eachRecord($store->name, function (Record $record) use ($store, $write, $mode, $actor, &$written): void {
            $entry = json_encode($this->setting($store, $record, $mode, $actor)->toArray(), ExportDocument::JSON_FLAGS);
            $write(($written === 0 ? "[\n" : ",\n") . preg_replace('/^/m', '        ', $entry));
            $written++;
        });

        $write($written === 0 ? $empty : "\n    ]\n}\n");

        return ['settings' => $written, 'categories' => count($categories)];
    }

    /**
     * Compare the store with a document.
     *
     * Encrypted values compare by ciphertext, so a re-encryption reads as a change.
     */
    public function diff(Store $store, ExportDocument $document, ?Actor $actor = null): StoreDiff
    {
        $current = $this->export($store, $document->mode === ExportMode::Plaintext ? ExportMode::Plaintext : ExportMode::Ciphertext, $actor)->settingsByIdentity();
        $incoming = $document->settingsByIdentity();
        $diff = ['added' => [], 'removed' => [], 'changed' => [], 'unchanged' => [], 'unknown' => []];

        foreach ($incoming as $identity => $setting) {
            $existing = $current[$identity] ?? null;

            $bucket = match (true) {
                ! $existing instanceof ExportedSetting    => 'added',
                $setting->redacted || $existing->redacted => 'unknown',
                default                                   => self::same($existing, $setting) ? 'unchanged' : 'changed',
            };
            $diff[$bucket][] = $identity;
        }

        foreach (array_keys($current) as $identity) {
            if (! isset($incoming[$identity])) {
                $diff['removed'][] = $identity;
            }
        }

        return new StoreDiff(...$diff);
    }

    private function setting(Store $store, Record $record, ExportMode $mode, ?Actor $actor): ExportedSetting
    {
        $make = static fn (mixed $value = null, ?string $ciphertext = null, bool $redacted = false, bool $hasValue = true): ExportedSetting => new ExportedSetting(
            $record->scope,
            $record->key,
            $record->locale,
            $value,
            $ciphertext,
            $redacted,
            $record->type,
            $record->encrypted,
            $record->locked,
            $hasValue,
        );

        if ($record->payload === null) {
            return $make(hasValue: false);
        }

        if (! $record->encrypted) {
            if ($this->isHidden($store, $record, $actor)) {
                return $make(redacted: true);
            }

            return $make($this->encoder->decode($record->key, $record->payload));
        }

        return match ($mode) {
            ExportMode::Redacted   => $make(redacted: true),
            ExportMode::Ciphertext => $make(ciphertext: $record->payload),
            ExportMode::Plaintext  => $make($this->encoder->decode($record->key, $this->encrypter->decrypt($record->payload))),
        };
    }

    /**
     * Whether a value stored in the clear belongs to a sensitive setting this actor may not see,
     * as a read and the history treat it. Trusted code (no actor, or the system) sees everything.
     */
    private function isHidden(Store $store, Record $record, ?Actor $actor): bool
    {
        if (! $actor instanceof Actor || $actor->isSystem()) {
            return false;
        }

        $subject = Subject::of($store->name, $record->key, $record->locale, $record->scope->owner(), $this->definitions->find($store, $record->key));

        return $subject->sensitive && ! $this->access->allows($actor, Ability::ViewSensitive, $subject);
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
