<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Policy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recover internal_note from deduped (soft-deleted) application records.
 *
 * The legacy book recorded internal notes per APPLICATION. During import, when
 * several applications shared one policy_no (group policies, re-applications,
 * renewals carrying the same policy_no), the importer kept ONE live row and
 * soft-deleted the rest. The soft-deleted rows DID import their internal_note,
 * but the surviving live row sometimes has an empty note — so a staff note that
 * exists in source is invisible on the policy.
 *
 * This copies the soft-deleted siblings' internal_note onto the live policy
 * that shares its policy_no, but ONLY when the live policy has no note of its
 * own (so a note the live row already carries is never overwritten). When more
 * than one soft-deleted sibling carries a note (e.g. group policies whose
 * sub-applications each noted a member count), the distinct notes are
 * concatenated with " | " so nothing is dropped.
 *
 * Idempotent: a live policy that already carries ANY internal_note is skipped,
 * so a second run writes nothing. Runs entirely off the live DB (no legacy
 * connection needed) — the notes already live on the soft-deleted rows.
 *
 *   php artisan policies:backfill-internal-note-twins [--dry-run]
 */
class BackfillInternalNoteFromDedupedTwins extends Command
{
    protected $signature = 'policies:backfill-internal-note-twins {--dry-run : report only, write nothing}';

    protected $description = 'Recover internal_note from soft-deleted deduped twins onto the live policy sharing its policy_no.';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        // Live policies with NO note that share a policy_no with a soft-deleted
        // sibling that HAS a note. policy_no is the dedup join key.
        $candidates = Policy::query()
            ->whereNull('deleted_at')
            ->whereNotNull('policy_no')
            ->where('policy_no', '<>', '')
            ->where(function ($q): void {
                $q->whereNull('internal_note')->orWhere('internal_note', '');
            })
            ->get(['id', 'policy_no', 'application_no']);

        // Pre-fetch every soft-deleted note once, grouped by policy_no, so the
        // match below is in-memory (O(1) queries) instead of a per-candidate
        // subquery — the full prod book makes the N+1 form take minutes.
        $notesByPolicyNo = Policy::onlyTrashed()
            ->whereIn('policy_no', $candidates->pluck('policy_no')->unique()->values())
            ->whereNotNull('internal_note')
            ->where('internal_note', '<>', '')
            ->get(['id', 'policy_no', 'internal_note'])
            ->groupBy('policy_no');

        $updated = 0;
        $concatCount = 0;
        $samples = [];

        foreach ($candidates as $live) {
            // Soft-deleted siblings (same policy_no, different row) with a note.
            $notes = ($notesByPolicyNo[$live->policy_no] ?? collect())
                ->reject(fn ($r) => (int) $r->id === (int) $live->id)
                ->pluck('internal_note')
                ->map(fn ($n) => trim((string) $n))
                ->filter()
                ->unique()
                ->values();

            if ($notes->isEmpty()) {
                continue;
            }

            $merged = $notes->implode(' | ');
            // internal_note is a string(255) — never exceed the column width.
            $merged = mb_substr($merged, 0, 255);

            if ($notes->count() > 1) {
                $concatCount++;
            }
            if (count($samples) < 10) {
                $samples[] = [$live->application_no ?? $live->id, $live->policy_no, mb_substr($merged, 0, 40)];
            }

            if (! $dry) {
                Policy::query()->whereKey($live->id)->update([
                    'internal_note' => $merged,
                    'updated_at' => DB::raw('NOW()'),
                ]);
            }
            $updated++;
        }

        if ($samples !== []) {
            $this->table(['live app_no / id', 'policy_no', 'note (recovered)'], $samples);
        }
        $this->info(sprintf(
            '%s %d live policies recovered a note (%d of them concatenated 2+ sibling notes).',
            $dry ? '[dry-run] would update' : 'Updated',
            $updated,
            $concatCount,
        ));

        return self::SUCCESS;
    }
}
