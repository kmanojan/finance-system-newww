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

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00', 'Asia/Colombo'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    }

    public function test_summary_requires_an_ordered_date_range_and_defaults_to_monday_through_sunday(): void
    {
        $this->get('/loans')->assertOk()
            ->assertSee('name="due_from" value="2026-11-23"', false)
            ->assertSee('name="due_to" value="2026-11-29"', false)
            ->assertSee('name="include_overdue" checked', false);
        $this->getJson('/loans/weekly-summary?due_from=2026-11-23&due_to=2026-11-29&include_overdue=invalid')
            ->assertUnprocessable()->assertJsonValidationErrors('include_overdue');
        $this->getJson('/loans/weekly-summary')->assertUnprocessable()->assertJsonValidationErrors(['due_from', 'due_to']);
        $this->getJson('/loans/weekly-summary?due_from=2026-11-29&due_to=2026-11-23')
            ->assertUnprocessable()->assertJsonValidationErrors('due_to');
        $this->getJson('/loans/weekly-summary?due_from=2026-11-31&due_to=2026-12-02')
            ->assertUnprocessable()->assertJsonValidationErrors('due_from');
    }

    public function test_whatsapp_message_shows_arrears_and_only_the_next_upcoming_due_with_real_payment_dates(): void
    {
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

        $this->travelTo(CarbonImmutable::parse('2026-11-23 09:00', 'Asia/Colombo'));
        $monday = $this->getJson('/loans/weekly-summary?due_from=2026-11-23&due_to=2026-11-23')
            ->assertOk()->assertJsonPath('count', 1)->json('message');
        $this->assertStringContainsString('*Due today* · 23 Nov 2026', $monday);
        $this->assertStringContainsString('Interest due · LKR 7,000 · Partially paid', $monday);
        $this->assertStringContainsString('Last paid · 22 Nov 2026', $monday);

        $this->travelTo(CarbonImmutable::parse('2026-11-25 09:00', 'Asia/Colombo'));
        $wednesday = $this->getJson('/loans/weekly-summary?search=LN-WEEK&page=99&due_from=2026-11-23&due_to=2026-12-31')
            ->assertOk()->assertJsonPath('count', 1)->json('message');
        $this->assertSame(<<<'TEXT'
*Loan payment update*
23 Nov 2026 to 31 Dec 2026
As of 25 Nov 2026 · Filtered loans

*Overdue payments*

*LN-WEEK · Example Capital*
*Overdue* · 23 Nov 2026
Original loan · LKR 100,000
Interest due · LKR 5,000 · Partially paid
Last paid · 25 Nov 2026

*Pending payments*

*LN-WEEK · Example Capital*
*Upcoming* · 30 Nov 2026
Original loan · LKR 100,000
Interest due · LKR 4,500 · Unpaid
Last paid · 25 Nov 2026
TEXT, $wednesday);

        $this->getJson('/loans/weekly-summary?due_from=2026-11-24&due_to=2026-11-29&include_overdue=0')
            ->assertOk()->assertExactJson(['count' => 0, 'message' => '', 'principal_review' => []]);
        $next = $this->getJson('/loans/weekly-summary?due_from=2026-11-24&due_to=2026-12-31&include_overdue=0')
            ->assertOk()->assertJsonPath('count', 1)->json('message');
        $this->assertStringContainsString('*Upcoming* · 30 Nov 2026', $next);
        $this->assertStringContainsString('*Pending payments*', $next);
        $this->assertStringNotContainsString('*Overdue payments*', $next);
        $this->assertStringNotContainsString('*Overdue*', $next);
        $this->assertDatabaseCount('transactions', 2);
    }

    public function test_inclusive_dates_order_and_status_use_the_sri_lankan_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-12-28 18:31', 'UTC'));
        $fields = ['lender_name' => 'Party A', 'principal_amount' => 300000, 'currency' => 'LKR', 'claimed_date' => '2027-10-01'];
        foreach ([
            ['LN-FUTURE', '2027-12-30', 'active'],
            ['LN-TODAY', '2027-12-29', 'active'],
            ['LN-LATE', '2027-12-28', 'defaulted'],
            ['LN-EARLY', '2027-12-27', 'active'],
            ['LN-LATER', '2027-12-31', 'active'],
            ['LN-DRAFT', '2027-12-28', 'pending'],
            ['LN-CLOSED', '2027-12-28', 'settled'],
        ] as [$code, $date, $status]) {
            DB::table('loans')->insert($fields + ['loan_code' => $code, 'maturity_date' => $date, 'status' => $status]);
        }
        $url = '/loans/weekly-summary?due_from=2027-12-28&due_to=2027-12-30&include_overdue=0';
        $message = $this->getJson($url)->assertOk()->assertJsonPath('count', 3)->json('message');
        $this->assertStringContainsString("*LN-LATE · Party A*\n*Overdue* · 28 Dec 2027\nOriginal loan · LKR 300,000", $message);
        $this->assertStringContainsString("*LN-TODAY · Party A*\n*Due today* · 29 Dec 2027", $message);
        $this->assertStringContainsString("*LN-FUTURE · Party A*\n*Upcoming* · 30 Dec 2027", $message);
        $this->assertStringContainsString("Principal due · LKR 300,000 · Unpaid\nLast paid · Not recorded", $message);
        $this->assertMatchesRegularExpression('/\*Overdue payments\*.*LN-LATE.*\*Pending payments\*.*LN-TODAY.*LN-FUTURE/s', $message);
        $this->assertSame(1, substr_count($message, '*Pending payments*'));
        $this->getJson($url.'&search=LN-LATE')->assertJsonPath('count', 1);
        $this->getJson($url.'&start_date=2027-12-01')->assertJsonPath('count', 0);
    }

    public function test_paid_interest_with_a_continuing_schedule_flags_old_principal_for_review_without_altering_it(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 09:00', 'Asia/Colombo'));
        $loan = DB::table('loans')->insertGetId([
            'loan_code' => 'LN-0026', 'lender_name' => 'Example', 'principal_amount' => 300000,
            'currency' => 'LKR', 'claimed_date' => '2026-05-04', 'status' => 'active', 'maturity_date' => '2026-07-07',
        ]);
        DB::table('loan_interest_schedule')->insert([
            ['loan_id' => $loan, 'due_date' => '2026-12-04', 'interest_amount' => 1000, 'paid_amount' => 1000, 'paid_date' => '2026-12-04', 'status' => 'paid'],
            ['loan_id' => $loan, 'due_date' => '2027-01-06', 'interest_amount' => 1000, 'paid_amount' => 0, 'paid_date' => null, 'status' => 'pending'],
        ]);

        $response = $this->getJson('/loans/payment-dues?status=active')->assertOk()
            ->assertJsonPath('as_of', '2026-12-29')->assertJsonPath('week_start', '2026-12-28')
            ->assertJsonPath('week_end', '2027-01-03')->assertJsonPath('overdue', [])->assertJsonPath('due_this_week', [])
            ->assertJsonPath('principal_review.0.loan_code', 'LN-0026')
            ->assertJsonPath('principal_review.0.maturity_date', '2026-07-07')
            ->assertJsonPath('principal_review.0.outstanding_principal', 300000)
            ->assertJsonPath('principal_review.0.interest_paid_through', '2026-12-04')
            ->assertJsonPath('principal_review.0.next_interest_due', '2027-01-06');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->getJson('/loans/weekly-summary?due_from=2026-12-28&due_to=2027-01-03')
            ->assertOk()->assertJsonPath('count', 0)->assertJsonPath('message', '')
            ->assertJsonPath('principal_review.0.loan_code', 'LN-0026');
        $this->travelTo(CarbonImmutable::parse('2027-01-04 09:00', 'Asia/Colombo'));
        $this->getJson('/loans/payment-dues')->assertJsonPath('overdue', [])
            ->assertJsonPath('due_this_week.0.payments.0.due_date', '2027-01-06')
            ->assertJsonPath('due_this_week.0.payments.0.principal_due', 0);
        $this->assertDatabaseHas('loans', ['id' => $loan, 'maturity_date' => '2026-07-07', 'status' => 'active']);
        $this->assertDatabaseCount('loan_principal_records', 0);
    }

    public function test_week_api_preserves_actual_arrears_and_returns_all_remaining_dates_through_sunday(): void
    {
        $fields = ['lender_name' => 'Example', 'principal_amount' => 10000, 'currency' => 'LKR',
            'claimed_date' => '2026-10-01', 'status' => 'active'];
        $loan = DB::table('loans')->insertGetId($fields + ['loan_code' => 'LN-MIX', 'maturity_date' => '2026-11-15']);
        $principalOnly = DB::table('loans')->insertGetId($fields + ['loan_code' => 'LN-ONLY', 'maturity_date' => '2026-11-12']);
        DB::table('loan_principal_records')->insert([
            'loan_id' => $principalOnly, 'record_type' => 'repayment', 'amount' => 2000, 'record_date' => '2026-11-11',
        ]);
        foreach ([
            ['2026-11-15', 120, 120, 'paid'], ['2026-11-23', 500, 250, 'partially_paid'],
            ['2026-11-24', 500, 0, 'skipped'], ['2026-11-25', 90.25, 0, 'pending'],
            ['2026-11-29', 100, 0, 'pending'], ['2026-11-30', 110, 0, 'pending'],
        ] as [$due, $amount, $paid, $status]) {
            DB::table('loan_interest_schedule')->insert([
                'loan_id' => $loan, 'due_date' => $due, 'interest_amount' => $amount,
                'paid_amount' => $paid, 'status' => $status,
            ]);
        }

        $this->getJson('/loans/payment-dues?page=8')->assertOk()
            ->assertJsonPath('principal_review', [])->assertJsonCount(2, 'overdue')
            ->assertJsonPath('overdue.0.loan_code', 'LN-ONLY')->assertJsonPath('overdue.0.payments.0.principal_due', 8000)
            ->assertJsonPath('overdue.1.loan_code', 'LN-MIX')->assertJsonCount(2, 'overdue.1.payments')
            ->assertJsonPath('overdue.1.payments.0.principal_due', 10000)
            ->assertJsonPath('overdue.1.payments.1.interest_due', 250)
            ->assertJsonCount(1, 'due_this_week')->assertJsonCount(2, 'due_this_week.0.payments')
            ->assertJsonPath('due_this_week.0.loan_code', 'LN-MIX')
            ->assertJsonPath('due_this_week.0.payments.0.interest_due', 90.25)
            ->assertJsonPath('due_this_week.0.payments.1.due_date', '2026-11-29');
        $this->getJson('/loans/payment-dues?search=LN-ONLY')->assertJsonCount(1, 'overdue')->assertJsonPath('due_this_week', []);
        auth()->logout();
        $this->getJson('/loans/payment-dues')->assertUnauthorized();
    }

    public function test_active_preview_carries_overdue_loans_across_pages_without_hiding_interest_or_duplicating_principal(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 09:00', 'Asia/Colombo'));
        $fields = ['lender_name' => 'Example', 'principal_amount' => 10000, 'currency' => 'LKR',
            'claimed_date' => '2026-10-01', 'status' => 'active'];
        $create = fn ($code, $maturity) => DB::table('loans')->insertGetId($fields + [
            'loan_code' => $code, 'maturity_date' => $maturity,
        ]);
        $principalFirst = $create('LN-0108', '2026-12-23');
        $principalOnly = $create('LN-0107', '2026-12-28');
        $interestOnly = $create('LN-0103', '2027-01-20');
        $daily = $create('LN-0099', null);
        $create('LN-LATER', '2027-01-04');
        $create('LN-UNDATED', null);
        foreach ([
            [$principalFirst, '2026-12-28', 100, 0, 'pending'],
            [$principalOnly, '2026-12-24', 100, 100, 'paid'],
            [$interestOnly, '2026-12-20', 300, 0, 'overdue'],
            [$daily, '2026-12-16', 200, 30, 'partially_paid'],
            [$daily, '2026-12-17', 200, 0, 'skipped'],
            [$daily, '2026-12-28', 200, 0, 'pending'],
        ] as [$loan, $due, $amount, $paid, $status]) {
            DB::table('loan_interest_schedule')->insert([
                'loan_id' => $loan, 'due_date' => $due, 'interest_amount' => $amount,
                'paid_amount' => $paid, 'status' => $status,
            ]);
        }

        $url = '/loans/weekly-summary?status=active&page=4&due_from=2026-12-28&due_to=2027-01-03';
        $message = $this->getJson($url)->assertOk()->assertJsonPath('count', 4)->json('message');
        $this->assertStringContainsString('earlier overdue payments', $message);
        $this->assertSame(1, substr_count($message, '*Overdue payments*'));
        $this->assertStringNotContainsString('*Pending payments*', $message);
        foreach (['LN-0108', 'LN-0107', 'LN-0103', 'LN-0099'] as $code) {
            $this->assertSame(1, substr_count($message, $code));
        }
        $this->assertStringContainsString("*LN-0108 · Example*\n*Overdue* · 23 Dec 2026\nOriginal loan · LKR 10,000\nPrincipal due · LKR 10,000 · Unpaid\n*Overdue* · 28 Dec 2026\nInterest due · LKR 100", $message);
        $this->assertStringContainsString('Interest through 28 Dec 2026 · LKR 370 · Partially paid', $message);
        $this->assertSame(2, substr_count($message, 'Principal due'));
        $this->assertSame(1, substr_count($message, 'Interest due · LKR 100'));
        $strict = $this->getJson($url.'&include_overdue=0')->assertOk()->assertJsonPath('count', 3)->json('message');
        $this->assertStringContainsString('LN-0108', $strict);
        $this->assertStringContainsString('Interest due · LKR 200', $strict);
        $this->assertStringNotContainsString('LN-0103', $strict);
        $this->assertStringNotContainsString('23 Dec 2026', $strict);
        $this->assertSame(1, substr_count($strict, 'Principal due'));
    }

    public function test_end_date_caps_arrears_and_a_future_range_does_not_pull_in_earlier_upcoming_payments(): void
    {
        foreach (['2026-11-19', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'] as $date) {
            DB::table('loans')->insert(['lender_name' => 'Example', 'principal_amount' => 500,
                'currency' => 'LKR', 'claimed_date' => '2026-11-01', 'maturity_date' => $date, 'status' => 'active']);
        }
        $this->getJson('/loans/weekly-summary?due_from=2026-11-20&due_to=2026-11-22')
            ->assertOk()->assertJsonPath('count', 1);
        $message = $this->getJson('/loans/weekly-summary?due_from=2026-11-27&due_to=2026-11-27')
            ->assertOk()->assertJsonPath('count', 3)->json('message');
        $this->assertStringNotContainsString('*Due today*', $message);
        $this->assertStringNotContainsString('26 Nov 2026', $message);
    }

    public function test_paid_and_skipped_rows_are_excluded_and_same_day_dues_share_one_block(): void
    {
        $fields = ['lender_name' => 'Example', 'principal_amount' => 10000, 'currency' => 'USD',
            'claimed_date' => '2026-10-01', 'maturity_date' => '2026-11-26'];
        $loan = DB::table('loans')->insertGetId($fields + ['loan_code' => 'LN-BOTH']);
        $paid = DB::table('loans')->insertGetId($fields + ['loan_code' => 'LN-PAID']);
        DB::table('loan_principal_records')->insert([
            ['loan_id' => $loan, 'record_type' => 'repayment', 'amount' => 2000, 'record_date' => '2026-11-24'],
            ['loan_id' => $loan, 'record_type' => 'repayment', 'amount' => 8000, 'record_date' => '2026-11-26'],
            ['loan_id' => $paid, 'record_type' => 'repayment', 'amount' => 10000, 'record_date' => '2026-11-23'],
        ]);
        DB::table('loan_interest_schedule')->insert([
            ['loan_id' => $loan, 'due_date' => '2026-11-15', 'interest_amount' => 1200, 'paid_amount' => 1200, 'status' => 'paid'],
            ['loan_id' => $loan, 'due_date' => '2026-11-23', 'interest_amount' => 2000, 'paid_amount' => 0, 'status' => 'skipped'],
            ['loan_id' => $loan, 'due_date' => '2026-11-26', 'interest_amount' => 100.35, 'paid_amount' => 0, 'status' => 'pending'],
        ]);
        $message = $this->getJson('/loans/weekly-summary?due_from=2026-11-01&due_to=2026-11-30')
            ->assertOk()->assertJsonPath('count', 1)->json('message');
        $this->assertSame(1, substr_count($message, 'LN-BOTH'));
        $this->assertStringContainsString('Interest due · USD 100.35 · Unpaid', $message);
        $this->assertStringContainsString('Principal due · USD 8,000 · Partially paid', $message);
        $this->assertStringContainsString('Last paid · 24 Nov 2026', $message);
    }
}
