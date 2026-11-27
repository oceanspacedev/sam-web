<?php

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-09 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('a sales gets the weekly report of its own plans and visits', function (): void {
    $org = $this->reportHierarchy();
    $sales = $this->reportSales($org, ['username' => 'abdurachim', 'nama_lengkap' => 'ABDURACHIM NR']);
    $visited = $this->reportOutlet($org);
    $open = $this->reportOutlet($org, ['kode_outlet' => 'D0456', 'nama_outlet' => 'JAYA PONSEL PLERED', 'distric' => 'Cirebon Kab.']);

    $this->planFor($sales, $visited, '2026-12-07', 'weekly');
    $this->planFor($sales, $open, '2026-12-07', 'weekly');
    $this->visitFor($sales, $visited, '2026-12-08');

    $this->actingAs($sales, 'sanctum')
        ->getJson('/api/planvisit/report')
        ->assertOk()
        ->assertJsonPath('meta.status', 'success')
        ->assertJsonPath('meta.message', 'Laporan live visit berhasil diambil')
        ->assertJsonPath('errors', null)
        ->assertJsonPath('data.week', [
            'week' => 50,
            'year' => 2026,
            'start' => '2026-12-07',
            'end' => '2026-12-13',
            'label' => 'Week 50 · 7 – 13 Des 2026',
            'locked' => false,
            'locked_at' => '2026-12-09T17:00:00+07:00',
        ])
        ->assertJsonPath('data.timezone', 'Asia/Jakarta')
        ->assertJsonPath('data.current_week', ['week' => 50, 'year' => 2026])
        ->assertJsonPath('data.as_of', '2026-12-09T10:00:00+07:00')
        ->assertJsonPath('data.user', ['id' => $sales->id, 'username' => 'abdurachim', 'nama_lengkap' => 'ABDURACHIM NR'])
        ->assertJsonPath('data.summary.total_plan', 2)
        ->assertJsonPath('data.summary.plan_tervisit', 1)
        ->assertJsonPath('data.summary.plan_tidak_tervisit', 1)
        ->assertJsonPath('data.summary.extracall', 0)
        ->assertJsonPath('data.summary.persen_plan_visit', 50)
        ->assertJsonPath('data.summary.status', ['key' => 'perlu_perhatian', 'label' => 'Perlu perhatian', 'color' => 'danger'])
        ->assertJsonCount(7, 'data.kunjungan_per_hari')
        ->assertJsonPath('data.kunjungan_per_hari.1', ['date' => '2026-12-08', 'day' => 'Selasa', 'total' => 1])
        ->assertJsonPath('data.total_kunjungan', 1)
        ->assertJsonPath('data.plan_belum_tervisit', [[
            'target_type' => 'outlet',
            'id' => $open->id,
            'kode_outlet' => 'D0456',
            'nama_outlet' => 'JAYA PONSEL PLERED',
            'distric' => 'Cirebon Kab.',
        ]]);
});

test('the own report ignores a user_id parameter', function (): void {
    $org = $this->reportHierarchy();
    $sales = $this->reportSales($org);
    $colleague = $this->reportSales($org);

    $this->planFor($colleague, $this->reportOutlet($org), '2026-12-07', 'weekly');

    $this->actingAs($sales, 'sanctum')
        ->getJson('/api/planvisit/report?user_id='.$colleague->id)
        ->assertOk()
        ->assertJsonPath('data.user.id', $sales->id)
        ->assertJsonPath('data.summary.total_plan', 0)
        ->assertJsonPath('data.summary.persen_plan_visit', null)
        ->assertJsonPath('data.summary.status', null);
});

test('the own report does not validate user_id or cluster_id', function (string $query): void {
    $sales = $this->reportSales();

    $this->actingAs($sales, 'sanctum')
        ->getJson('/api/planvisit/report?'.$query)
        ->assertOk()
        ->assertJsonPath('data.user.id', $sales->id);
})->with([
    'non-numeric user' => ['user_id=abc'],
    'zero user' => ['user_id=0'],
    'unknown cluster' => ['cluster_id=999999'],
    'non-numeric cluster' => ['cluster_id=xyz&user_id=-5'],
]);

test('the team report rejects invalid filters', function (string $query): void {
    $this->actingAs($this->reportAdmin(), 'sanctum')
        ->getJson('/api/planvisit/report/team?'.$query)
        ->assertStatus(422);
})->with([
    'non-numeric user' => ['user_id=abc'],
    'zero user' => ['user_id=0'],
    'negative user' => ['user_id=-1'],
    'zero cluster' => ['cluster_id=0'],
    'negative cluster' => ['cluster_id=-1'],
    'non-numeric cluster' => ['cluster_id=xyz'],
]);

test('the week can be chosen by week and year, tahun, or date', function (string $query, int $week, int $year): void {
    $this->actingAs($this->reportSales(), 'sanctum')
        ->getJson('/api/planvisit/report?'.$query)
        ->assertOk()
        ->assertJsonPath('data.week.week', $week)
        ->assertJsonPath('data.week.year', $year)
        ->assertJsonPath('data.current_week', ['week' => 50, 'year' => 2026]);
})->with([
    'week + year' => ['week=48&year=2026', 48, 2026],
    'week + tahun' => ['week=2&tahun=2025', 2, 2025],
    'week only uses the current year' => ['week=3', 3, 2026],
    'date' => ['date=2026-01-01', 1, 2026],
    'iso week-year differs from the calendar year' => ['date=2025-12-29', 1, 2026],
    'sunday of week 53' => ['date=2027-01-03', 53, 2026],
    'monday of week 1' => ['date=2027-01-04', 1, 2027],
]);

test('an invalid week is rejected', function (string $query): void {
    $this->actingAs($this->reportSales(), 'sanctum')
        ->getJson('/api/planvisit/report?'.$query)
        ->assertStatus(422);
})->with([
    'week 0' => ['week=0&year=2026'],
    'week 54' => ['week=54&year=2026'],
    'week 53 of a 52-week year' => ['week=53&year=2027'],
    'bad date' => ['date=not-a-date'],
    // `date` is a calendar date in Asia/Jakarta. This moment is Monday 00:00 WIB (2027-W01)
    // but Sunday in UTC (2026-W53); it is refused rather than guessed.
    'timestamp with offset' => ['date=2027-01-03T17:00:00Z'],
    'date with time' => ['date=2027-01-03 17:00:00'],
    'other date format' => ['date=03-01-2027'],
]);

test('a rejected date says which format is expected', function (): void {
    $this->actingAs($this->reportSales(), 'sanctum')
        ->getJson('/api/planvisit/report?date=2027-01-03T17:00:00Z')
        ->assertStatus(422)
        ->assertJsonPath('meta.status', 'error');

    $this->actingAs($this->reportAdmin(), 'sanctum')
        ->getJson('/api/planvisit/report/team?date=2027-01-03T17:00:00Z')
        ->assertStatus(422);
});

test('the report endpoints need a login', function (string $url): void {
    $this->getJson($url)->assertUnauthorized();
})->with(['/api/planvisit/report', '/api/planvisit/report/team']);

test('the own report needs the plan visit permission', function (): void {
    $this->actingAs($this->reportUser(), 'sanctum')
        ->getJson('/api/planvisit/report')
        ->assertForbidden();
});

test('a sales cannot open the team report', function (): void {
    $org = $this->reportHierarchy();
    $sales = $this->reportSales($org);
    $this->planFor($this->reportSales($org), $this->reportOutlet($org), '2026-12-07', 'weekly');

    $this->actingAs($sales, 'sanctum')
        ->getJson('/api/planvisit/report/team')
        ->assertForbidden()
        ->assertJsonPath('meta.status', 'error');
});

test('the team report lists every sales for a full-access viewer', function (): void {
    $org = $this->reportHierarchy();
    $otherOrg = $this->reportHierarchy();
    $first = $this->reportSales($org, ['nama_lengkap' => 'FIRST']);
    $second = $this->reportSales($otherOrg, ['nama_lengkap' => 'SECOND']);
    $firstOutlet = $this->reportOutlet($org);

    $this->planFor($first, $firstOutlet, '2026-12-07', 'weekly');
    $this->visitFor($first, $firstOutlet, '2026-12-08');
    $this->planFor($second, $this->reportOutlet($otherOrg), '2026-12-07', 'weekly');

    $this->actingAs($this->reportAdmin(), 'sanctum')
        ->getJson('/api/planvisit/report/team?week=50&year=2026')
        ->assertOk()
        ->assertJsonPath('meta.message', 'Laporan live visit tim berhasil diambil')
        ->assertJsonPath('data.week.label', 'Week 50 · 7 – 13 Des 2026')
        ->assertJsonPath('data.timezone', 'Asia/Jakarta')
        ->assertJsonPath('data.current_week', ['week' => 50, 'year' => 2026])
        ->assertJsonPath('data.filters', ['cluster_id' => null])
        ->assertJsonPath('data.summary.sales_count', 2)
        ->assertJsonPath('data.summary.total_plan', 2)
        ->assertJsonPath('data.summary.plan_tervisit', 1)
        ->assertJsonPath('data.summary.persen_plan_visit', 50)
        ->assertJsonPath('data.rows.0.user.nama_lengkap', 'FIRST')
        ->assertJsonPath('data.rows.0.persen_plan_visit', 100)
        ->assertJsonPath('data.rows.0.status', ['key' => 'tercapai', 'label' => 'Tercapai', 'color' => 'success'])
        ->assertJsonPath('data.summary.status.color', 'danger')
        ->assertJsonPath('data.rows.0.kunjungan_per_hari', [
            'senin' => 0, 'selasa' => 1, 'rabu' => 0, 'kamis' => 0, 'jumat' => 0, 'sabtu' => 0, 'minggu' => 0,
        ])
        ->assertJsonPath('data.rows.1.user.nama_lengkap', 'SECOND')
        ->assertJsonStructure(['data' => ['as_of', 'rows' => [['user' => ['id', 'username', 'nama_lengkap'], 'atasan', 'clusters', 'total_plan', 'plan_tervisit', 'plan_tidak_tervisit', 'extracall', 'persen_plan_visit', 'persen_extracall', 'porsi_plan', 'status', 'kunjungan_per_hari']]]]);
});

test('a scoped viewer only sees sales inside its organizational scope', function (): void {
    $org = $this->reportHierarchy();
    $otherOrg = $this->reportHierarchy();
    $inside = $this->reportSales($org, ['nama_lengkap' => 'INSIDE']);
    $outside = $this->reportSales($otherOrg, ['nama_lengkap' => 'OUTSIDE']);

    $this->planFor($inside, $this->reportOutlet($org), '2026-12-07', 'weekly');
    $this->planFor($outside, $this->reportOutlet($otherOrg), '2026-12-07', 'weekly');

    $viewer = $this->reportAdmin('cluster', $org);

    $this->actingAs($viewer, 'sanctum')
        ->getJson('/api/planvisit/report/team')
        ->assertOk()
        ->assertJsonPath('data.summary.sales_count', 1)
        ->assertJsonPath('data.rows.0.user.nama_lengkap', 'INSIDE');

    // Asking for someone outside the scope returns nothing rather than their numbers.
    $this->actingAs($viewer, 'sanctum')
        ->getJson('/api/planvisit/report/team?user_id='.$outside->id)
        ->assertOk()
        ->assertJsonPath('data.summary.sales_count', 0)
        ->assertJsonPath('data.summary.persen_plan_visit', null)
        ->assertJsonPath('data.rows', []);

    $this->actingAs($viewer, 'sanctum')
        ->getJson('/api/planvisit/report/team?cluster_id='.$otherOrg['cluster_id'])
        ->assertOk()
        ->assertJsonPath('data.rows', []);
});

test('the team report filters by cluster and by user', function (): void {
    $org = $this->reportHierarchy();
    $otherOrg = $this->reportHierarchy();
    $first = $this->reportSales($org, ['nama_lengkap' => 'FIRST']);
    $second = $this->reportSales($otherOrg, ['nama_lengkap' => 'SECOND']);

    $this->planFor($first, $this->reportOutlet($org), '2026-12-07', 'weekly');
    $this->planFor($second, $this->reportOutlet($otherOrg), '2026-12-07', 'weekly');

    $admin = $this->reportAdmin();

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/planvisit/report/team?cluster_id='.$otherOrg['cluster_id'])
        ->assertOk()
        ->assertJsonPath('data.filters', ['cluster_id' => $otherOrg['cluster_id']])
        ->assertJsonPath('data.summary.sales_count', 1)
        ->assertJsonPath('data.rows.0.user.nama_lengkap', 'SECOND');

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/planvisit/report/team?user_id='.$first->id)
        ->assertOk()
        ->assertJsonPath('data.summary.sales_count', 1)
        ->assertJsonPath('data.rows.0.user.id', $first->id);

    $this->actingAs($admin, 'sanctum')
        ->getJson('/api/planvisit/report/team?cluster_id=999999')
        ->assertStatus(422);
});

test('the user resource tells the app which report menus to show', function (): void {
    $this->actingAs($this->reportSales(), 'sanctum')
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('data.user.permissions.can_view_plan_visit_report', true)
        ->assertJsonPath('data.user.permissions.can_view_team_plan_visit_report', false);

    $this->actingAs($this->reportAdmin(), 'sanctum')
        ->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('data.user.permissions.can_view_plan_visit_report', true)
        ->assertJsonPath('data.user.permissions.can_view_team_plan_visit_report', true);
});

test('the reports use a fixed number of queries whatever the amount of data', function (string $url, string $actor): void {
    $org = $this->reportHierarchy();
    $viewer = $actor === 'admin' ? $this->reportAdmin() : $this->reportSales($org);

    $seed = function (int $salesCount) use ($org, $viewer, $actor): void {
        for ($i = 0; $i < $salesCount; $i++) {
            $sales = $actor === 'admin' ? $this->reportSales($org) : $viewer;
            $planned = $this->reportOutlet($org);
            $visited = $this->reportOutlet($org);

            $this->planFor($sales, $planned, '2026-12-07', 'weekly');
            $this->planFor($sales, $visited, '2026-12-08');
            $this->visitFor($sales, $visited, '2026-12-10');
        }
    };

    $count = function () use ($url, $viewer): int {
        // Repeat the request so one-off cache warm-ups are not counted.
        $this->actingAs(User::findOrFail($viewer->id), 'sanctum')->getJson($url)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs(User::findOrFail($viewer->id), 'sanctum')->getJson($url)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $seed(2);
    $few = $count();

    $seed(8);
    $many = $count();

    expect($many)->toBe($few)->and($few)->toBeLessThan(25);
})->with([
    'own report' => ['/api/planvisit/report', 'sales'],
    'team report' => ['/api/planvisit/report/team', 'admin'],
]);
