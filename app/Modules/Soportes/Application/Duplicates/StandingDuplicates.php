<?php

namespace App\Modules\Soportes\Application\Duplicates;

use App\Modules\Soportes\Domain\ReceiptStatus;
use App\Modules\Soportes\Infrastructure\Models\Receipt;
use App\Modules\Soportes\Infrastructure\Models\ReceiptFile;
use Illuminate\Database\Query\Builder;

/**
 * The receipt each marked receipt may still duplicate, for the screens.
 * The mark (possible_duplicate_of) names the earliest match at upload. A
 * rejection is final, so while that receipt is not rejected it is still
 * the earliest match. Once it is, the earliest earlier match that is not
 * rejected takes its place, or none. A whole page costs at most two more
 * queries, however many receipts it holds.
 */
final class StandingDuplicates
{
    /**
     * @param  iterable<Receipt>  $receipts  With possibleDuplicate loaded (id and status).
     * @return array<int, int> Receipt id => the id of the receipt it may duplicate.
     */
    public function of(iterable $receipts): array
    {
        $standing = [];
        $stale = [];

        foreach ($receipts as $receipt) {
            $original = $receipt->possibleDuplicate;

            if ($original === null) {
                continue;
            }

            if ($original->status === ReceiptStatus::Rejected) {
                $stale[$receipt->id] = $receipt;
            } else {
                $standing[$receipt->id] = $original->id;
            }
        }

        if ($stale === []) {
            return $standing;
        }

        $hashes = ReceiptFile::query()
            ->whereIn('soporte_id', array_keys($stale))
            ->whereNotNull('sha256')
            ->get(['soporte_id', 'sha256'])
            ->groupBy('soporte_id');

        /** @var Builder|null $query */
        $query = null;

        foreach ($stale as $id => $receipt) {
            $part = Receipt::query()
                ->matching($receipt->company, $receipt->client_id, $receipt->amount, $receipt->paid_at, $hashes->get($id)?->pluck('sha256')->all() ?? [])
                ->where('id', '<', $id)
                ->toBase()
                ->selectRaw('? as receipt_id, min(id) as match_id', [$id]);

            $query = $query === null ? $part : $query->unionAll($part);
        }

        foreach ($query->get() as $row) {
            if ($row->match_id !== null) {
                $standing[(int) $row->receipt_id] = (int) $row->match_id;
            }
        }

        return $standing;
    }
}
