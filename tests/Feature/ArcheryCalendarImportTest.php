<?php

namespace Tests\Feature;

use App\Models\NadolazeciTurnir;
use App\Models\TipoviTurnira;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ArcheryCalendarImportTest extends TestCase
{
    use DatabaseTransactions;

    private const CALENDAR = 'https://kalendar.archery.hr/?year=';

    private const EVENTS = <<<'HTML'
        <select name="year"><option value="2027" selected>2027.</option></select>
        <table class="rk-tbl"><tbody>
            <tr class="rk-month-row"><td colspan="6">OŽUJAK</td></tr>
            <tr class="kal-row" data-row-id="OŽUJAK-0">
                <td data-label="Datum">06.03.2027. – 07.03.2027.</td>
                <td data-label="Naziv">Prvenstvo Hrvatske odrasli <a class="kal-poziv-badge">Poziv</a></td>
                <td data-label="Format">WA 2x18 +OR</td>
                <td data-label="Mjesto">Rijeka</td>
                <td data-label="Organizator">Streličarski klub Rijeka</td>
                <td data-label="Status"><span>Prijave otvorene</span></td>
            </tr>
            <tr class="kal-detail-row"><td colspan="6">Prvenstvo Hrvatske odrasli</td></tr>
            <tr class="kal-row">
                <td data-label="Naziv">Otkazani turnir</td><td data-label="Datum">14.03.2027.</td>
                <td data-label="Mjesto">Zagreb</td><td data-label="Format">WA720</td>
                <td data-label="Status"><span>Otkazano</span></td>
            </tr>
            <tr class="kal-row">
                <td data-label="Datum">28.11.2027.</td><td data-label="Naziv">Varaždin Big Ten</td>
                <td data-label="Format">3x18</td><td data-label="Mjesto">Varaždin</td>
            </tr>
        </tbody></table>
        HTML;

    public function test_admin_imports_both_years_and_repeating_preserves_manual_details(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 27), function () {
            Http::preventStrayRequests();
            Http::fake([
                self::CALENDAR.'2026' => Http::response(str_replace('2027', '2026', self::EVENTS)),
                self::CALENDAR.'2027' => Http::response(self::EVENTS),
            ]);
            $admin = User::query()->create([
                'name' => 'Test admin',
                'email' => Str::uuid().'@example.test',
                'password' => 'test-password',
                'rola' => 1,
            ]);
            $this->actingAs($admin);
            $url = route('admin.nadolazeci_turniri.import_archery');
            $this->post($url)->assertRedirect(route('admin.nadolazeci_turniri.index'))
                ->assertSessionHas('archery_import_report.ok', true)
                ->assertSessionHas('archery_import_report.output', fn ($output) => str_contains($output, 'Kreirano: 2')
                    && str_contains($output, 'Preskočeno (prošli): 2'));
            Http::assertSentCount(2);
            $event = NadolazeciTurnir::where('naziv', 'Prvenstvo Hrvatske odrasli')->sole();
            $this->assertSame('2027-03-06', $event->datum->toDateString());
            $this->assertSame('2027-03-07', $event->datum_do->toDateString());
            $this->assertStringStartsWith('Turnir traje dva dana', $event->napomena);
            $this->assertSame('Streličarski klub Rijeka', $event->organizator);
            $this->assertSame('WA 2x18', $event->tipTurnira->naziv);
            $this->assertDatabaseHas('nadolazeci_turniri', [
                'naziv' => 'Varaždin Big Ten',
                'tipovi_turnira_id' => TipoviTurnira::where('naziv', '3x18 BIG TEN')->sole()->id,
            ]);
            $this->assertDatabaseMissing('nadolazeci_turniri', ['naziv' => 'Otkazani turnir']);
            $event->update(['napomena' => '1. i 2. smjena', 'updated_by' => $admin->id]);
            $this->post($url)->assertSessionHas('archery_import_report.output', fn ($output) => str_contains($output, 'Kreirano: 0')
                && str_contains($output, 'Ažurirano: 0') && str_contains($output, 'Preskočeno (postojeći zapisi): 2'));
            $this->assertSame('1. i 2. smjena', $event->refresh()->napomena);
            $this->assertSame($admin->id, $event->updated_by);
        });
    }

    public function test_unpublished_next_year_returning_the_same_calendar_is_not_counted_twice(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 1), function () {
            Http::fake([
                self::CALENDAR.'2027' => Http::response(self::EVENTS),
                self::CALENDAR.'2028' => Http::response(self::EVENTS),
            ]);
            $this->artisan('turniri:import-archery', ['--dry-run' => true])
                ->expectsOutput('Obrađeno: 2 (dry-run)')->assertSuccessful();
            Http::assertSentCount(2);
            $this->assertDatabaseMissing('nadolazeci_turniri', ['naziv' => 'Varaždin Big Ten']);
        });
    }

    public function test_custom_source_honours_skip_existing_and_preserves_club_fields_when_updating(): void
    {
        $url = 'https://example.test/2027';
        Http::fake([$url => Http::response(self::EVENTS)]);
        $tournament = NadolazeciTurnir::create([
            'naziv' => 'Varaždin Big Ten 2027',
            'datum' => '2027-11-28',
            'mjesto' => 'Varaždin',
            'tipovi_turnira_id' => 1,
            'napomena' => 'Druga smjena',
            'kotizacija_iznos' => 20,
            'is_zakljucan' => true,
        ]);
        $options = ['--url' => $url, '--year' => [2027], '--include-past' => true];
        $this->artisan('turniri:import-archery', $options + ['--skip-existing' => true])
            ->expectsOutput('Preskočeno (postojeći zapisi): 1')->assertSuccessful();
        $this->assertSame('Varaždin Big Ten 2027', $tournament->refresh()->naziv);
        $this->artisan('turniri:import-archery', $options)
            ->expectsOutput('Ažurirano: 1')->assertSuccessful();
        $this->assertSame('Varaždin Big Ten', $tournament->refresh()->naziv);
        $this->assertSame('3x18 BIG TEN', $tournament->tipTurnira->naziv);
        $this->assertSame('Druga smjena', $tournament->napomena);
        $this->assertSame('20.00', $tournament->kotizacija_iznos);
        $this->assertTrue($tournament->is_zakljucan);
        Http::assertSentCount(2);
    }

    public function test_unrecognized_source_reports_failure_before_writing_either_year(): void
    {
        Http::fake([
            self::CALENDAR.'2027' => Http::response(self::EVENTS),
            self::CALENDAR.'2028' => Http::response('<html>Maintenance</html>'),
        ]);
        $this->artisan('turniri:import-archery', ['--year' => [2027, 2028], '--include-past' => true])
            ->expectsOutputToContain('Nije prepoznat format kalendara')->assertFailed();
        $this->assertDatabaseMissing('nadolazeci_turniri', ['naziv' => 'Varaždin Big Ten']);
    }
}
