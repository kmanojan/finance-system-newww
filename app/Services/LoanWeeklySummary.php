<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LoanWeeklySummary
{
    public static function text(Collection $loans, Collection $schedulesByLoan, Collection $recordsByLoan, Collection $parties, bool $filtered): string
    {
        $today = CarbonImmutable::today('Asia/Colombo');
        $todayKey = $today->toDateString();
        $monday = $today->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $sunday = $today->endOfWeek(CarbonInterface::SUNDAY)->toDateString();
        $nextMonday = $today->startOfWeek(CarbonInterface::MONDAY)->addWeek()->toDateString();
        $nextSunday = $today->endOfWeek(CarbonInterface::SUNDAY)->addWeek()->toDateString();
        $inNextWeek = fn (?string $date) => $date !== null && $date >= $nextMonday && $date <= $nextSunday;
        $inWeek = fn (?string $date) => $date !== null && $date >= $monday && $date <= $sunday;

        $references = $loans->where('status', '!=', 'pending')->flatMap(fn ($loan) => $schedulesByLoan
            ->get($loan->id, collect())->map(fn ($row) => "LOAN-INT-{$loan->id}-{$row->id}"))->all();
        $transactions = collect();
        foreach (array_chunk($references, 500) as $chunk) {
            $transactions = $transactions->concat(DB::table('transactions')->where('type', 'expense')
                ->whereIn('reference_no', $chunk)->where('amount', '>', 0)
                ->get(['reference_no', 'transaction_date', 'amount', 'currency', 'payment_status']));
        }
        $transactions = $transactions->groupBy('reference_no');

        $pending = [];
        $weekly = [];
        $nextWeek = [];
        $missingSchedules = [];
        foreach ($loans->where('status', '!=', 'pending')->sortBy('lender_name', SORT_NATURAL | SORT_FLAG_CASE) as $loan) {
            $borrowedOn = self::date($loan->claimed_date ?: $loan->start_date);
            if ($borrowedOn && $borrowedOn > $todayKey) {
                continue;
            }
            $open = in_array($loan->status, ['active', 'defaulted'], true);
            $schedules = $schedulesByLoan->get($loan->id, collect());
            $records = $recordsByLoan->get($loan->id, collect())
                ->filter(fn ($row) => ! $row->record_date || self::date($row->record_date) <= $todayKey);
            $balance = LoanBalanceService::calculate($loan, $schedules, $records);
            $money = fn (int $amount) => $loan->currency.' '.number_format($amount / 100, 2);
            $code = $loan->loan_code ?: 'LN-'.str_pad($loan->id, 4, '0', STR_PAD_LEFT);
            $party = $parties->get($loan->party_id)?->name ?: $loan->lender_name;
            $party = trim(preg_replace('/\s+/u', ' ', $party ?? '')) ?: 'Party not recorded';
            $heading = "{$code} | {$party}";

            $dueNow = $dueLater = $undatedDue = 0;
            $dueLines = [];
            $nextDueLines = [];
            $payments = [];
            $lastInterest = null;
            foreach ($schedules as $period) {
                $due = self::date($period->due_date);
                $reference = "LOAN-INT-{$loan->id}-{$period->id}";
                $entries = self::interestEntries($loan, $period, $transactions->get($reference, collect()));
                $paid = 0;
                $dates = [];
                $undatedPaid = false;
                foreach ($entries as $entry) {
                    $date = $entry['date'];
                    if ($date && $date > $todayKey) {
                        continue;
                    }
                    $paid += $entry['amount'];
                    if (! $date) {
                        $undatedPaid = true;

                        continue;
                    }
                    $dates[] = $date;
                    $lastInterest = max($lastInterest, $date);
                    if ($inWeek($date)) {
                        $for = $due ? ' (due '.self::label($due).')' : '';
                        $payments[$date][] = $entry['kind'].': '.$money($entry['amount']).$for;
                    }
                }

                $amount = self::cents($period->interest_amount);
                $remaining = max(0, $amount - $paid);
                if ($period->status === 'skipped' || $amount <= 0) {
                    continue;
                }
                if ($open && $remaining > 0) {
                    if ($due === null) {
                        $undatedDue += $remaining;
                    } elseif ($due <= $todayKey) {
                        $dueNow += $remaining;
                    } else {
                        $dueLater += $remaining;
                    }
                }
                if ($inWeek($due) && ($open || $paid > 0)) {
                    $dueLines[] = 'Interest due '.self::label($due).': '.$money($amount).' | '
                        .self::paymentStatus($paid, $remaining, $money).self::paidDates($dates, $undatedPaid);
                } elseif ($inNextWeek($due) && $open && $remaining > 0) {
                    $nextDueLines[] = 'Interest due '.self::label($due).': '.$money($amount).' | '
                        .self::paymentStatus($paid, $remaining, $money).self::paidDates($dates, $undatedPaid);
                }
            }

            $repayments = $records->where('record_type', 'repayment')->where('amount', '>', 0);
            $principalDates = [];
            foreach ($repayments as $record) {
                $date = self::date($record->record_date);
                if ($date) {
                    $principalDates[] = $date;
                }
                if ($inWeek($date)) {
                    $payments[$date][] = 'Principal repayment: '.$money(self::cents($record->amount));
                }
            }
            $maturity = self::date($loan->maturity_date);
            $outstanding = self::cents($balance['outstanding_principal']);
            if (($inWeek($maturity) && ($open || $repayments->isNotEmpty())) || ($inNextWeek($maturity) && $open && $outstanding > 0)) {
                $principalDue = 'Principal due '.self::label($maturity).': '.$money(self::cents($balance['total_borrowed'])).' | '
                    .self::paymentStatus(self::cents($balance['principal_repaid']), $outstanding, $money)
                    .self::paidDates($principalDates, $repayments->contains(fn ($row) => ! $row->record_date));
                if ($inWeek($maturity)) {
                    $dueLines[] = $principalDue;
                } else {
                    $nextDueLines[] = $principalDue;
                }
            }

            $details = [
                $heading,
                'Original principal: '.$money(self::cents($loan->principal_amount)).' | Outstanding principal: '.$money($outstanding),
                'Last interest paid: '.self::label($lastInterest).' | Last principal paid: '.self::label($principalDates ? max($principalDates) : null),
            ];
            if ($dueNow + $dueLater + $undatedDue > 0) {
                $interest = ['Pending scheduled interest: '.$money($dueNow + $dueLater + $undatedDue)];
                $interest[] = 'Due through '.self::label($todayKey).': '.$money($dueNow).' | Due later: '.$money($dueLater);
                if ($undatedDue > 0) {
                    $interest[] = 'Due date not recorded: '.$money($undatedDue);
                }
                $pending[] = implode("\n", [...$details, ...$interest]);
            }
            if ($open && $schedules->isEmpty() && $balance['contracted_interest'] > 0) {
                $missingSchedules[] = $heading;
            }
            if ($nextDueLines) {
                $nextWeek[] = implode("\n", [...$details, ...$nextDueLines]);
            }
            if ($dueLines || $payments) {
                ksort($payments);
                $activity = [];
                foreach ($payments as $date => $entries) {
                    $activity[] = 'Paid '.self::label($date).': '.implode(' | ', $entries);
                }
                $weekly[] = implode("\n", [...$details, ...$dueLines, ...($activity ?: ['No payment recorded this week.'])]);
            }
        }

        $message = [
            'Good day,',
            '',
            'Loan payment update | '.self::label($monday).' to '.self::label($sunday),
            'As of '.self::label($todayKey).' (Sri Lanka time) · '.($filtered ? 'Filtered loans' : 'All recorded loans'),
            '',
            '1. Pending interest on active and defaulted loans',
            $pending ? implode("\n\n", $pending) : 'No unpaid scheduled interest in scope.',
        ];
        if ($missingSchedules) {
            $message[] = 'Interest schedule missing for: '.implode('; ', $missingSchedules).'. Amounts require review.';
        }
        $message = [...$message, '', '2. Payments due or recorded this week',
            $weekly ? implode("\n\n", $weekly) : 'No scheduled dues or recorded payments this week.',
            '', '3. Next week’s payables | '.self::label($nextMonday).' to '.self::label($nextSunday),
            $nextWeek ? implode("\n\n", $nextWeek) : 'No unpaid scheduled interest or principal due next week.'];

        return implode("\n", $message);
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
                $entries[] = ['amount' => $amount, 'date' => self::date($transaction->transaction_date), 'kind' => 'Interest payment'];
            }
        }

        $legacy = self::cents($period->paid_amount) - $ledgerAmount;
        if ($legacy > 0) {
            $date = self::date($period->paid_date);
            $borrowed = self::date($loan->claimed_date ?: $loan->start_date);
            $withheld = $date && $loan->is_upfront_interest && $date === $borrowed && $date === self::date($period->due_date);
            $entries[] = ['amount' => $legacy, 'date' => $date, 'kind' => $withheld ? 'Interest withheld at borrowing' : 'Interest recorded on schedule'];
        }

        return $entries;
    }

    private static function paymentStatus(int $paid, int $remaining, callable $money): string
    {
        if ($remaining === 0) {
            return 'Paid';
        }

        $status = $paid > 0 ? 'Partially paid '.$money($paid) : 'Unpaid';

        return $status.' | Remaining: '.$money($remaining);
    }

    private static function paidDates(array $dates, bool $missing): string
    {
        $dates = array_unique($dates);
        sort($dates);
        $result = $dates ? ' | Paid on '.implode(', ', array_map(self::label(...), $dates)) : '';

        return $result.($missing ? ' | Some paid amounts have no recorded date' : '');
    }

    private static function cents($amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function date(?string $value): ?string
    {
        return $value ? substr($value, 0, 10) : null;
    }

    private static function label(?string $date): string
    {
        return $date ? CarbonImmutable::parse($date)->format('j M Y') : 'Not recorded';
    }
}
