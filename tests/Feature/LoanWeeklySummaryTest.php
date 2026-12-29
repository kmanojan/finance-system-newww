<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoanWeeklySummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_uses_calendar_weeks_and_recorded_payment_dates(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $company = DB::table('companies')->insertGetId(['name' => 'Example company']);
        $department = DB::table('departments')->insertGetId(['company_id' => $company, 'name' => 'Finance']);
        $category = DB::table('categories')->insertGetId(['company_id' => $company, 'name' => 'Interest', 'type' => 'expense']);
        $party = DB::table('parties')->insertGetId(['name' => 'Example Capital', 'types' => 'lender']);
        $fields = ['party_id' => $party, 'lender_name' => 'Legacy lender name', 'principal_amount' => 100000,
            'currency' => 'LKR', 'interest_method' => 'fixed_amount', 'claimed_date' => '2026-10-01', 'status' => 'active'];
        $loan = DB::table('loans')->insertGetId($fields + ['loan_code' => 'LN-WEEK', 'maturity_date' => '2026-12-06']);
        DB::table('loans')->insert(array_replace($fields, ['loan_code' => 'LN-DRAFT', 'status' => 'pending']));
        $period = DB::table('loan_interest_schedule')->insertGetId([
            'loan_id' => $loan, 'due_date' => '2026-11-23', 'interest_amount' => 10000,
            'paid_amount' => 5000, 'paid_date' => '2026-11-24', 'status' => 'partially_paid',
        ]);
        foreach (['2026-11-22' => 3000, '2026-11-24' => 2000] as $date => $amount) {
            DB::table('transactions')->insert([
                'type' => 'expense', 'category_id' => $category, 'department_id' => $department, 'amount' => $amount,
                'currency' => 'LKR', 'transaction_date' => $date, 'reference_no' => "LOAN-INT-{$loan}-{$period}", 'payment_status' => 'completed',
            ]);
        }
        DB::table('loan_interest_schedule')->insert([
            ['loan_id' => $loan, 'due_date' => '2026-11-29', 'interest_amount' => 1200, 'paid_amount' => 1200, 'paid_date' => '2026-11-25', 'status' => 'paid'],
            ['loan_id' => $loan, 'due_date' => '2026-11-30', 'interest_amount' => 4500, 'paid_amount' => 0, 'paid_date' => null, 'status' => 'pending'],
            ['loan_id' => $loan, 'due_date' => '2026-12-02', 'interest_amount' => 600, 'paid_amount' => 600, 'paid_date' => '2026-11-21', 'status' => 'paid'],
            ['loan_id' => $loan, 'due_date' => '2026-12-07', 'interest_amount' => 8000, 'paid_amount' => 0, 'paid_date' => null, 'status' => 'pending'],
        ]);
        DB::table('loan_principal_records')->insert([
            ['loan_id' => $loan, 'record_type' => 'repayment', 'amount' => 20000, 'record_date' => '2026-11-25'],
            ['loan_id' => $loan, 'record_type' => 'draw', 'amount' => 1000, 'record_date' => '2026-11-25'],
        ]);

        // The same two calendar weeks apply on Monday and Wednesday.
        $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00', 'Asia/Colombo'));
        $monday = $this->getJson('/loans/weekly-summary')->assertOk()->json('message');
        $this->assertStringContainsString('Loan payment update | 23 Nov 2026 to 29 Nov 2026', $monday);
        $this->assertStringContainsString('Next week’s payables | 30 Nov 2026 to 6 Dec 2026', $monday);
        $this->assertStringNotContainsString('Paid 24 Nov 2026:', $monday);

        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00', 'Asia/Colombo'));
        $wednesday = $this->getJson('/loans/weekly-summary?search=LN-WEEK&page=99')->assertOk()->json('message');
        [$current, $next] = explode('3. Next week’s payables', $wednesday);
        $this->assertStringContainsString('LN-WEEK | Example Capital', $current);
        $this->assertStringContainsString('Original principal: LKR 100,000.00 | Outstanding principal: LKR 81,000.00', $current);
        $this->assertStringContainsString('Last interest paid: 25 Nov 2026 | Last principal paid: 25 Nov 2026', $current);
        $this->assertStringContainsString('Pending scheduled interest: LKR 17,500.00', $current);
        $this->assertStringContainsString('Interest due 23 Nov 2026: LKR 10,000.00 | Partially paid LKR 5,000.00 | Remaining: LKR 5,000.00 | Paid on 22 Nov 2026, 24 Nov 2026', $current);
        $this->assertStringContainsString('Paid 24 Nov 2026: Interest payment: LKR 2,000.00 (due 23 Nov 2026)', $current);
        $this->assertStringContainsString('Paid 25 Nov 2026: Interest recorded on schedule: LKR 1,200.00 (due 29 Nov 2026) | Principal repayment: LKR 20,000.00', $current);
        $this->assertStringNotContainsString('Paid 22 Nov 2026:', $current);
        $this->assertStringNotContainsString('LN-DRAFT', $wednesday);
        $this->assertStringContainsString('30 Nov 2026 to 6 Dec 2026', $next);
        $this->assertStringContainsString('Interest due 30 Nov 2026: LKR 4,500.00 | Unpaid', $next);
        $this->assertStringContainsString('Principal due 6 Dec 2026: LKR 101,000.00 | Partially paid', $next);
        $this->assertStringNotContainsString('Interest due 2 Dec 2026', $next);
        $this->assertStringNotContainsString('7 Dec 2026', $next);
        $this->assertDatabaseCount('transactions', 2);
    }
}
