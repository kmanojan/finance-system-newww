<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LoanPaymentDues
{
    /** Calculate dated balances in cents once for the API and WhatsApp preview. */
    public static function forLoans(
        Collection $loans,
        Collection $schedulesByLoan,
        Collection $recordsByLoan,
        Collection $parties,
        string $today,
    ): iterable {
        $loans = $loans->whereIn('status', ['active', 'defaulted'])
            ->filter(fn ($loan) => self::date($loan->claimed_date ?: $loan->start_date) <= $today);

        $references = $loans->flatMap(fn ($loan) => $schedulesByLoan
            ->get($loan->id, collect())->map(fn ($row) => "LOAN-INT-{$loan->id}-{$row->id}"))->all();
        $transactions = collect();
        foreach (array_chunk($references, 500) as $chunk) {
            $transactions = $transactions->concat(DB::table('transactions')->where('type', 'expense')
                ->whereIn('reference_no', $chunk)->where('amount', '>', 0)
                ->get(['reference_no', 'transaction_date', 'amount', 'currency', 'payment_status']));
        }
        $transactions = $transactions->groupBy('reference_no');

        foreach ($loans as $loan) {
            $schedules = $schedulesByLoan->get($loan->id, collect());
            $records = $recordsByLoan->get($loan->id, collect())
                ->filter(fn ($row) => self::date($row->record_date) <= $today);
            $repayments = $records->where('record_type', 'repayment')->where('amount', '>', 0);
            $lastPaid = self::date($repayments->max('record_date'));
            $dues = [];
            $maturity = self::date($loan->maturity_date);
            $lastSettledPeriod = null;

            foreach ($schedules as $period) {
                $reference = "LOAN-INT-{$loan->id}-{$period->id}";
                $paid = 0;
                foreach (self::interestEntries($loan, $period, $transactions->get($reference, collect())) as $entry) {
                    if ($entry['date'] > $today) {
                        continue;
                    }
                    $paid += $entry['amount'];
                    $lastPaid = max($lastPaid, $entry['date']);
                }

                $due = self::date($period->due_date);
                $remaining = self::cents($period->interest_amount) - $paid;
                if (! $due || $period->status === 'skipped') {
                    continue;
                }
                if ($remaining <= 0 && $paid > 0 && self::cents($period->interest_amount) > 0 && $due <= $today) {
                    $lastSettledPeriod = max($lastSettledPeriod, $due);
                }
                if ($remaining > 0) {
                    $dues[$due]['interest'] = ($dues[$due]['interest'] ?? 0) + $remaining;
                    $dues[$due]['interestPaid'] = ($dues[$due]['interestPaid'] ?? false) || $paid > 0;
                }
            }

            ksort($dues);
            $nextInterest = array_key_first($dues);
            $review = null;
            if ($maturity) {
                $balance = LoanBalanceService::calculate($loan, $schedules, $records);
                $principal = self::cents($balance['outstanding_principal']);
                // A continuing, current schedule conflicts with a past maturity. Keep the
                // principal outstanding and flag it for review, never infer a repayment.
                if ($principal > 0 && $loan->status === 'active' && $maturity < $today
                    && $lastSettledPeriod !== null && $lastSettledPeriod >= $maturity
                    && $nextInterest !== null && $nextInterest >= $today) {
                    $review = [
                        'maturity_date' => $maturity,
                        'outstanding_principal' => $principal / 100,
                        'interest_paid_through' => $lastSettledPeriod,
                        'next_interest_due' => $nextInterest,
                        'reason' => 'interest_schedule_continues_after_maturity',
                    ];
                } elseif ($principal > 0) {
                    $dues[$maturity]['principal'] = $principal;
                    $dues[$maturity]['principalPaid'] = $balance['principal_repaid'] > 0;
                }
            }

            $code = $loan->loan_code ?: 'LN-'.str_pad($loan->id, 4, '0', STR_PAD_LEFT);
            $party = $parties->get($loan->party_id)?->name ?: $loan->lender_name;
            $party = trim(preg_replace('/\s+/u', ' ', $party ?? '')) ?: 'Party not recorded';
            yield [
                'loan_id' => $loan->id,
                'loan_code' => $code,
                'party' => $party,
                'currency' => $loan->currency,
                'original_principal' => self::cents($loan->principal_amount) / 100,
                'last_paid_date' => $lastPaid,
                'dues' => $dues,
                'review' => $review,
            ];
        }
    }

    public static function thisWeek(iterable $loans, CarbonImmutable $asOf): array
    {
        $today = $asOf->toDateString();
        $monday = $asOf->startOfWeek(CarbonInterface::MONDAY);
        $sunday = $monday->addDays(6)->toDateString();
        $groups = ['overdue' => [], 'due_this_week' => []];
        $review = [];
        foreach ($loans as $loan) {
            $dues = $loan['dues'];
            $conflict = $loan['review'];
            unset($loan['dues'], $loan['review']);
            if ($conflict) {
                $review[] = $loan + $conflict;
            }
            ksort($dues);
            foreach ($dues as $date => $amounts) {
                if ($date > $sunday) {
                    break;
                }
                $group = $date < $today ? 'overdue' : 'due_this_week';
                $groups[$group][$loan['loan_id']] ??= $loan + ['payments' => []];
                $groups[$group][$loan['loan_id']]['payments'][] = [
                    'due_date' => $date,
                    'interest_due' => ($amounts['interest'] ?? 0) / 100,
                    'principal_due' => ($amounts['principal'] ?? 0) / 100,
                ];
            }
        }

        return [
            'as_of' => $today,
            'week_start' => $monday->toDateString(),
            'week_end' => $sunday,
            'overdue' => collect($groups['overdue'])->sortBy('payments.0.due_date')->values()->all(),
            'due_this_week' => collect($groups['due_this_week'])->sortBy('payments.0.due_date')->values()->all(),
            'principal_review' => $review,
        ];
    }

    private static function interestEntries(object $loan, object $period, Collection $transactions): array
    {
        $entries = [];
        $ledgerAmount = 0;
        foreach ($transactions as $transaction) {
            $amount = self::cents($transaction->amount);
            // An existing ledger row cannot also be treated as an unlinked legacy payment.
            $ledgerAmount += $amount;
            if ($transaction->currency === $loan->currency && $transaction->payment_status === 'completed') {
                $entries[] = ['amount' => $amount, 'date' => self::date($transaction->transaction_date)];
            }
        }

        $legacy = self::cents($period->paid_amount) - $ledgerAmount;
        if ($legacy > 0) {
            $entries[] = ['amount' => $legacy, 'date' => self::date($period->paid_date)];
        }

        return $entries;
    }

    private static function cents($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function date(?string $value): ?string
    {
        return $value ? substr($value, 0, 10) : null;
    }
}
