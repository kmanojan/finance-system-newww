<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class LoanWeeklySummary
{
    /** @return array{count: int, message: string, principal_review: array} */
    public static function build(
        iterable $loans,
        string $today,
        string $from,
        string $to,
        bool $filtered,
        bool $includeOverdue = true,
    ): array {
        $review = [];
        $sections = [];
        $loanCount = 0;
        $hasEarlierDues = false;
        foreach ($loans as $loan) {
            $conflict = $loan['review'];
            if ($conflict && $conflict['maturity_date'] <= $to && ($includeOverdue || $conflict['maturity_date'] >= $from)) {
                $review[] = ['loan_id' => $loan['loan_id'], 'loan_code' => $loan['loan_code']] + $conflict;
            }
            $dues = self::reportDues($loan['dues'], $from, $to, $today, $includeOverdue);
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
                $sections[$group][array_key_first($payments)][] = self::loanBlock($loan, $payments, $today);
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
            'principal_review' => $review,
            'message' => $messages ? $header."\n\n".implode("\n\n", $messages) : '',
        ];
    }

    private static function loanBlock(array $loan, array $dues, string $today): string
    {
        $heading = str_replace('*', '∗', $loan['loan_code'].' · '.$loan['party']);
        $money = fn (int $amount) => $loan['currency'].' '.number_format($amount / 100, $amount % 100 ? 2 : 0);
        $lines = ["*{$heading}*"];
        foreach ($dues as $date => $amounts) {
            $status = match (true) {
                $date < $today => 'Overdue',
                $date === $today => 'Due today',
                default => 'Upcoming',
            };
            $lines[] = "*{$status}* · ".self::label($date);
            if ($date === array_key_first($dues)) {
                $lines[] = 'Original loan · '.$money((int) round($loan['original_principal'] * 100));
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
        $lines[] = 'Last paid · '.self::label($loan['last_paid_date']);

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

    private static function label(?string $date): string
    {
        return $date ? CarbonImmutable::parse($date)->format('j M Y') : 'Not recorded';
    }
}
