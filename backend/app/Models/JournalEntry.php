<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

public function createAndPost(
        array $data,
        string $companyId,
        EloquentModel $source,
        ?EloquentModel $actor = null,
        array $metadata = []
    ): JournalEntry {
        return DB::transaction(function () use (
            $data,
            $companyId,
            $source,
            $actor,
            $metadata
        ) {
            $existing = $this->findBySource($source, $companyId);

            if ($existing) {
                throw ValidationException::withMessages([
                    'source' => 'A journal entry already exists for this source document.',
                ]);
            }

            // Lock fiscal year before generating the sequence number.
            // This prevents concurrent transactions generating the same number.
            $fiscalYear = FiscalYear::whereKey($data['fiscal_year_id'])
                ->where('company_id', $companyId)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();

            if (!$fiscalYear) {
                throw ValidationException::withMessages([
                    'fiscal_year_id' => 'Selected fiscal year is invalid or closed.',
                ]);
            }

            $data['entry_number'] = $data['entry_number']
                ?? $this->generateEntryNumber(
                    $companyId,
                    $data['entry_date'],
                    $data['fiscal_year_id']
                );

            $data['source_type'] = $source->getMorphClass();
            $data['source_id'] = $source->getKey();

            return $this->createEntry(
                data: $data,
                companyId: $companyId,
                isManual: false,
                shouldPost: true,
                actor: $actor,
                metadata: $metadata
            );
        });
    }