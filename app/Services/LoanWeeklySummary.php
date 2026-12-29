<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LoanWeeklySummary
{
    /** @return array{count: int, message: string} */
    public static function build(
        Collection $loans,
        Collection $schedulesByLoan,
        Collection $recordsByLoan,
        Collection $parties,
        string $from,
        string $to,
        bool $filtered,
        bool $includeOverdue = true,
    ): array {
        $today = CarbonImmutable::today('Asia/Colombo')->toDateString();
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

        $sections = [];
        $loanCount = 0;
        $hasEarlierDues = false;
        foreach ($loans as $loan) {
            $schedules = $schedulesByLoan->get($loan->id, collect());
            $records = $recordsByLoan->get($loan->id, collect())
                ->filter(fn ($row) => self::date($row->record_date) <= $today);
            $repayments = $records->where('record_type', 'repayment')->where('amount', '>', 0);
            $lastPaid = self::date($repayments->max('record_date'));
            $dues = [];
            $maturity = self::date($loan->maturity_date);
            if ($maturity) {
                $balance = LoanBalanceService::calculate($loan, $schedules, $records);
                $principal = self::cents($balance['outstanding_principal']);
                if ($principal > 0) {
                    $dues[$maturity]['principal'] = $principal;
                    $dues[$maturity]['principalPaid'] = $balance['principal_repaid'] > 0;
                }
            }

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
                if ($due && $period->status !== 'skipped' && $remaining > 0) {
                    $dues[$due]['interest'] = ($dues[$due]['interest'] ?? 0) + $remaining;
                    $dues[$due]['interestPaid'] = ($dues[$due]['interestPaid'] ?? false) || $paid > 0;
                }
            }

            $dues = self::reportDues($dues, $from, $to, $today, $includeOverdue);
            $next = array_key_first($dues);
            if ($next === null) {
                continue;
            }

            $hasEarlierDues = $hasEarlierDues || $next < $from;
            $loanCount++;
            $groups = [];
            foreach ($dues as $date => $amounts) {
                $groups[$date < $today ? 'overdue' : 'pending'][$date] = $amounts;
            }
            foreach ($groups as $group => $payments) {
                $sections[$group][array_key_first($payments)][] = self::loanBlock(
                    $loan, $parties, $payments, $today, $lastPaid,
                );
            }
        }

        $messages = [];
        foreach (['overdue' => 'Overdue payments', 'pending' => 'Pending payments'] as $group => $title) {
            if (isset($sections[$group])) {
                ksort($sections[$group]);
                $messages[] = "*{$title}*";
                foreach ($sections[$group] as $blocks) {
                    array_push($messages, ...$blocks);
                }
            }
        }
        $range = $from === $to ? self::label($from) : self::label($from).' to '.self::label($to);
        if ($hasEarlierDues) {
            $range .= ' + earlier overdue payments';
        }
        $header = "*Loan payment update*\n{$range}\nAs of ".self::label($today).($filtered ? ' · Filtered loans' : '');

        return [
            'count' => $loanCount,
            'message' => $messages ? $header."\n\n".implode("\n\n", $messages) : '',
        ];
    }

    private static function loanBlock(object $loan, Collection $parties, array $dues, string $today, ?string $lastPaid): string
    {
        $code = $loan->loan_code ?: 'LN-'.str_pad($loan->id, 4, '0', STR_PAD_LEFT);
        $party = $parties->get($loan->party_id)?->name ?: $loan->lender_name;
        $party = trim(preg_replace('/\s+/u', ' ', $party ?? '')) ?: 'Party not recorded';
        $heading = str_replace('*', '∗', "{$code} · {$party}");
        $money = fn (int $amount) => $loan->currency.' '.number_format($amount / 100, $amount % 100 ? 2 : 0);
        $lines = ["*{$heading}*"];
        foreach ($dues as $date => $amounts) {
            $status = match (true) {
                $date < $today => 'Overdue',
                $date === $today => 'Due today',
                default => 'Upcoming',
            };
            $lines[] = "*{$status}* · ".self::label($date);
            if ($date === array_key_first($dues)) {
                $lines[] = 'Original loan · '.$money(self::cents($loan->principal_amount));
            }
            foreach (['interest', 'principal'] as $kind) {
                if (! isset($amounts[$kind])) {
                    continue;
                }
                $payment = $amounts[$kind.'Paid'] ? 'Partially paid' : 'Unpaid';
                $label = ucfirst($kind).' due';
                if ($kind === 'interest' && isset($amounts['interestThrough'])) {
                    $label = 'Interest through '.self::label($amounts['interestThrough']);
                }
                $lines[] = $label.' · '.$money($amounts[$kind])." · {$payment}";
            }
        }
        $lines[] = 'Last paid · '.self::label($lastPaid);

        return implode("\n", $lines);
    }

    private static function reportDues(array $dues, string $from, string $to, string $today, bool $includeOverdue): array
    {
        ksort($dues);
        $selected = [];
        $firstOverdueInterest = null;
        foreach ($dues as $date => $amounts) {
            if ($date > $to) {
                break;
            }
            if ($date < $from && (! $includeOverdue || $date >= $today)) {
                continue;
            }
            // Carry arrears separately so they never hide the next payment in the range.
            if ($date >= $today) {
                $selected[$date] = $amounts;
                break;
            }

            // Keep the principal's own due date, but total repeated overdue interest once.
            if (isset($amounts['interest'])) {
                $firstOverdueInterest ??= $date;
                if ($firstOverdueInterest !== $date) {
                    $selected[$firstOverdueInterest]['interest'] += $amounts['interest'];
                    $selected[$firstOverdueInterest]['interestPaid'] = $selected[$firstOverdueInterest]['interestPaid'] || $amounts['interestPaid'];
                    $selected[$firstOverdueInterest]['interestThrough'] = $date;
                    unset($amounts['interest'], $amounts['interestPaid']);
                }
            }
            if ($amounts) {
                $selected[$date] = $amounts;
            }
        }

        return $selected;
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

    private static function label(?string $date): string
    {
        return $date ? CarbonImmutable::parse($date)->format('j M Y') : 'Not recorded';
    }
}
