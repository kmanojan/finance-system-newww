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
            ->assertSee('name="due_to" value="2026-11-29"', false);
        $this->getJson('/loans/weekly-summary')->assertUnprocessable()->assertJsonValidationErrors(['due_from', 'due_to']);
        $this->getJson('/loans/weekly-summary?due_from=2026-11-29&due_to=2026-11-23')
            ->assertUnprocessable()->assertJsonValidationErrors('due_to');
        $this->getJson('/loans/weekly-summary?due_from=2026-11-31&due_to=2026-12-02')
            ->assertUnprocessable()->assertJsonValidationErrors('due_from');
    }

    public function test_whatsapp_message_shows_only_the_first_unpaid_due_and_real_payment_dates(): void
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
*Pending loan payments*
23 Nov 2026 to 31 Dec 2026
As of 25 Nov 2026 · Filtered loans

*LN-WEEK · Example Capital*
*Overdue* · 23 Nov 2026
Original loan · LKR 100,000
Interest due · LKR 5,000 · Partially paid
Last paid · 25 Nov 2026
TEXT, $wednesday);

        // The later interest and maturity fall in range, but an earlier instalment is unpaid.
        $this->getJson('/loans/weekly-summary?due_from=2026-11-24&due_to=2026-12-31')
            ->assertOk()->assertExactJson(['count' => 0, 'message' => '']);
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
        $url = '/loans/weekly-summary?due_from=2027-12-28&due_to=2027-12-30';
        $message = $this->getJson($url)->assertOk()->assertJsonPath('count', 3)->json('message');
        $this->assertStringContainsString("*LN-LATE · Party A*\n*Overdue* · 28 Dec 2027\nOriginal loan · LKR 300,000", $message);
        $this->assertStringContainsString("*LN-TODAY · Party A*\n*Due today* · 29 Dec 2027", $message);
        $this->assertStringContainsString("*LN-FUTURE · Party A*\n*Upcoming* · 30 Dec 2027", $message);
        $this->assertStringContainsString("Principal due · LKR 300,000 · Unpaid\nLast paid · Not recorded", $message);
        $this->assertMatchesRegularExpression('/LN-LATE.*LN-TODAY.*LN-FUTURE/s', $message);
        $this->getJson($url.'&search=LN-LATE')->assertJsonPath('count', 1);
        $this->getJson($url.'&start_date=2027-12-01')->assertJsonPath('count', 0);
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
