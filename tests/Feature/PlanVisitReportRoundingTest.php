<?php

use App\Filament\Pages\LaporanPlanVisit;
use App\Models\User;
use Carbon\Carbon;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsPlanVisitReportData;

uses(BuildsPlanVisitReportData::class);

/*
 * One week with the ratios that used to be rounded twice (to one decimal by the
 * report, then to a whole number by the page), so the page showed one percent
 * more than Excel:
 *
 *   Adi   5/13 = 38.46%  -> 38 (was 39 on the page)
 *   Dewi 17/19 = 89.47%  -> 89 (was 90 on the page, with the amber badge)
 *   team extracall 17/54 = 31.48% -> 31 (was 32 on the page)
 *
 * The API, the rendered page and the exported cells must all show the same number.
 */
beforeEach(function (): void {
    Carbon::setTestNow('2026-12-09 10:00:00');

    $org = $this->reportHierarchy();

    // name => [plans, visited plans, extracall]; together 54 plans, 41 visited, 17 extracall.
    $team = [
        'budi' => [10, 10, 2],
        'dewi' => [19, 17, 0],
        'siti' => [12, 9, 3],
        'adi' => [13, 5, 9],
        'eko' => [0, 0, 3],
    ];

    $this->sales = [];

    foreach ($team as $username => [$plans, $visited, $extracall]) {
        $sales = $this->reportSales($org, ['username' => $username, 'nama_lengkap' => strtoupper($username).' SALES']);
        $this->sales[$username] = $sales;

        for ($i = 0; $i < $plans; $i++) {
            $outlet = $this->reportOutlet($org);
            $this->planFor($sales, $outlet, '2026-12-07', 'weekly');

            if ($i < $visited) {
                $this->visitFor($sales, $outlet, '2026-12-08');
            }
        }

        for ($i = 0; $i < $extracall; $i++) {
            $this->visitFor($sales, $this->reportOutlet($org), '2026-12-09');
        }
    }

    $this->admin = $this->reportAdmin();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('the api returns whole percentages rounded once', function (): void {
    $response = $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/planvisit/report/team')
        ->assertOk()
        ->assertJsonPath('data.summary.total_plan', 54)
        ->assertJsonPath('data.summary.plan_tervisit', 41)
        ->assertJsonPath('data.summary.extracall', 17)
        // 41/54 = 75.93, 17/54 = 31.48, 41/58 = 70.69
        ->assertJsonPath('data.summary.persen_plan_visit', 76)
        ->assertJsonPath('data.summary.persen_extracall', 31)
        ->assertJsonPath('data.summary.porsi_plan', 71);

    $rows = collect($response->json('data.rows'))->keyBy('user.username');

    expect($rows['adi']['persen_plan_visit'])->toBe(38)
        ->and($rows['adi']['persen_extracall'])->toBe(69)
        ->and($rows['adi']['status']['key'])->toBe('perlu_perhatian')
        ->and($rows['dewi']['persen_plan_visit'])->toBe(89)
        // 89 is below 90: Siap-siap, and it is shown as 89, never as 90.
        ->and($rows['dewi']['status'])->toBe(['key' => 'siap_siap', 'label' => 'Siap-siap', 'color' => 'warning'])
        ->and($rows['siti']['persen_plan_visit'])->toBe(75)
        ->and($rows['budi']['persen_plan_visit'])->toBe(100)
        ->and($rows['eko']['persen_plan_visit'])->toBeNull();

    // The raw JSON carries integers, not 38.0 or 38.5.
    expect($response->getContent())->toContain('"persen_plan_visit":38,')
        ->and($response->getContent())->toContain('"persen_plan_visit":89,')
        ->and($response->getContent())->not->toContain('38.5')
        ->and($response->getContent())->not->toContain('89.5');

    $this->actingAs(User::findOrFail($this->sales['adi']->id), 'sanctum')
        ->getJson('/api/planvisit/report')
        ->assertOk()
        ->assertJsonPath('data.summary.persen_plan_visit', 38)
        ->assertJsonPath('data.summary.persen_extracall', 69);
});

test('the page and the exported workbook show the same percentages as the api', function (): void {
    $this->actingAs($this->admin);

    $page = Livewire::test(LaporanPlanVisit::class);
    $html = $page->html();

    /** The text of one sales' row in a section of the page. */
    $rowText = fn (string $key, string $username): string => trim(preg_replace('/\s+/', ' ', strip_tags(lpvRowHtml($html, $key, $this->sales[$username]->id))));

    // Ranking: name, percentage.
    expect($rowText('lpv-rank', 'adi'))->toContain('38%')->not->toContain('39%')
        ->and($rowText('lpv-rank', 'dewi'))->toContain('89%')->not->toContain('90%');

    // Summary cards: the team's extracall is 31% of the plan, not 32%; % plan visit is 76%.
    $page->assertSee('31% dari plan')
        ->assertDontSee('32% dari plan')
        ->assertSee('76%');

    // Detail per Sales: % plan visit and % extracall of each sales.
    expect($rowText('lpv-detail', 'adi'))->toContain('38%')->toContain('69%')->not->toContain('39%')
        ->and($rowText('lpv-detail', 'dewi'))->toContain('89%')->not->toContain('90%');

    // A provisional week keeps every % plan visit badge gray.
    // (Filament draws gray, its default badge colour, without an fi-color class.)
    expect(lpvPercentBadge(lpvRowHtml($html, 'lpv-detail', $this->sales['dewi']->id), '89%'))->toContain('fi-badge')->not->toContain('fi-color');

    Carbon::setTestNow('2026-12-14 00:00:00');
    $page = Livewire::test(LaporanPlanVisit::class)->set('week', 50);
    $html = $page->html();
    $page->assertSee('Tidak Tervisit')->assertDontSee('Belum Tervisit');

    // Once final, Dewi's 89% carries the amber "Siap-siap" badge, in the table and in the ranking.
    $dewiId = $this->sales['dewi']->id;
    expect(lpvPercentBadge(lpvRowHtml($html, 'lpv-detail', $dewiId), '89%'))->toContain('fi-color-warning')
        ->and(lpvPercentBadge(lpvRowHtml($html, 'lpv-rank', $dewiId), '89%'))->toContain('fi-color-warning')
        ->and(lpvRowHtml($html, 'lpv-detail', $dewiId))->not->toContain('90%');

    $page->call('exportExcel')->assertFileDownloaded('laporan-live-visit-2026-W50.xlsx');

    $path = tempnam(sys_get_temp_dir(), 'plan-visit-rounding').'.xlsx';
    file_put_contents($path, base64_decode($page->effects['download']['content']));
    $sheet = IOFactory::load($path)->getActiveSheet();
    @unlink($path);

    $shown = [];
    for ($row = 2; $row <= $sheet->getHighestRow(); $row++) {
        $shown[$sheet->getCell('A'.$row)->getValue()] = [
            $sheet->getCell('I'.$row)->getFormattedValue(),
            $sheet->getCell('J'.$row)->getFormattedValue(),
        ];
    }

    // The displayed cell values: the same whole numbers as the api and the page.
    expect($shown['adi'])->toBe(['38%', '69%'])
        ->and($shown['dewi'])->toBe(['89%', '0%'])
        ->and($shown['siti'])->toBe(['75%', '25%'])
        ->and($shown['budi'])->toBe(['100%', '20%'])
        ->and($shown['eko'])->toBe(['–', '–']);
});

test('porsi plan badges use the porsi thresholds and a sales without a plan gets its own hint', function (): void {
    $this->actingAs($this->admin);

    Carbon::setTestNow('2026-12-14 00:00:00');
    $html = Livewire::test(LaporanPlanVisit::class)->set('week', 50)
        // Budi: 10 / (10 + 2) = 83% and Siti: 9 / (9 + 3) = 75% are green as porsi plan (>= 70).
        ->assertSee('EKO SALES extracall 3 tanpa plan')
        ->assertDontSee('plan cuma tervisit 0')
        ->assertSee('ADI SALES extracall 9 tapi plan cuma tervisit 5')
        ->html();

    $porsiBadge = fn (string $username, string $percent): string => lpvPercentBadge(lpvRowHtml($html, 'lpv-porsi', $this->sales[$username]->id), $percent);

    expect($porsiBadge('budi', '83%'))->toContain('fi-color-success')
        ->and($porsiBadge('siti', '75%'))->toContain('fi-color-success')
        // Adi: 5 / (5 + 9) = 36% is red.
        ->and($porsiBadge('adi', '36%'))->toContain('fi-color-danger')
        // Eko has no planned visit: 0 / 3 = 0%.
        ->and($porsiBadge('eko', '0%'))->toContain('fi-color-danger');
});

/**
 * The HTML of one sales' row: 'lpv-rank' (ranking list item), 'lpv-porsi'
 * (Plan vs Extracall row) or 'lpv-detail' (Filament table row of Detail per Sales).
 */
function lpvRowHtml(string $html, string $section, int $userId): string
{
    $pattern = match ($section) {
        'lpv-rank' => '/wire:key="lpv-rank-'.$userId.'".*?<\/li>/s',
        'lpv-porsi' => '/wire:key="lpv-porsi-'.$userId.'".*?<\/tr>/s',
        'lpv-detail' => '/wire:key="[^"]*\.table\.records\.'.$userId.'".*?<\/tr>/s',
    };

    expect(preg_match($pattern, $html, $match))->toBe(1);

    return $match[0];
}

/** The opening tag of the badge (Filament badge or table badge column) that shows $percent. */
function lpvPercentBadge(string $rowHtml, string $percent): string
{
    expect(preg_match('/<(?:span|div)[^>]*fi-badge[^>]*>(?:(?!<\/(?:span|div)>).)*?'.preg_quote($percent, '/').'/s', $rowHtml, $match))->toBe(1);

    return $match[0];
}
