<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Assessment;
use App\Models\Role;
use App\Models\Template;
use App\Models\User;
use App\Models\Vacancy;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TaggedApplicationsCsvTest extends TestCase
{
    use RefreshDatabase;

    private function vacancy(): Vacancy
    {
        $template = Template::create([
            'type' => 'CSV export test', 'template' => json_encode(['Interview' => 100]), 'status' => 1,
        ]);

        return Vacancy::create([
            'cycle' => 2026, 'position_title' => 'Teaching Position',
            'salary_grade' => 11, 'base_pay' => 27000, 'office_level' => 1,
            'qualifications' => 'Required', 'vacancy' => 1, 'status' => 1,
            'template_id' => $template->id, 'level1_status' => 1, 'level2_status' => 0,
        ]);
    }

    private function applicant(Vacancy $vacancy, string $code, int $station): Application
    {
        return Application::create([
            'vacancy_id' => $vacancy->id, 'application_code' => $code,
            'first_name' => 'Synthetic', 'middle_name' => 'A', 'last_name' => 'Dela Cruz, Jr.',
            'sitio' => 'Sitio', 'barangay' => 'Barangay', 'municipality' => 'Town',
            'zip' => 6300, 'age' => 30, 'gender' => 'Female',
            'civil_status' => 'Single', 'religion' => 'None', 'disability' => 'None',
            'ethnic_group' => 'None', 'email' => 'synthetic@example.test',
            'phone' => '09123456789', 'station_id' => $station,
        ]);
    }

    public function test_active_staff_can_download_only_tagged_records_for_the_selected_vacancy(): void
    {
        // Use an isolated, in-memory station reference DB, never the live HRMIS database.
        $original = config('database.connections.mysql_2');
        DB::purge('mysql_2');
        config(['database.connections.mysql_2' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);

        try {
            Schema::connection('mysql_2')->create('stations', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('code');
            });
            DB::connection('mysql_2')->table('stations')->insert([
                'id' => 7, 'name' => 'Synthetic School', 'code' => '123456',
            ]);

            $staff = User::factory()->create();
            Role::create(['user_id' => $staff->id, 'level' => 1, 'status' => 1]);
            $vacancy = $this->vacancy();
            $tagged = $this->applicant($vacancy, 'CSV-TAGGED', 7);
            $division = $this->applicant($vacancy, 'CSV-DIVISION', 0);
            $division->update(['first_name' => '=1+1']);
            $this->applicant($vacancy, 'CSV-UNTAGGED', -1);
            $this->applicant($this->vacancy(), 'CSV-OTHER', 7);
            Assessment::create([
                'application_id' => $tagged->id, 'template_id' => $vacancy->template_id,
                'assessment' => json_encode(['Interview' => 42]), 'status' => 2,
            ]);

            $url = route('admin.applications.vacancy.show.tagged.export', $vacancy);
            $response = $this->actingAs($staff)->get($url);
            $response->assertOk()->assertDownload('tagged-applications-' . $vacancy->id . '-' . now()->format('Y-m-d') . '.csv');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $csv = $response->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
            $stream = fopen('php://temp', 'w+');
            fwrite($stream, substr($csv, 3));
            rewind($stream);
            $headers = fgetcsv($stream, 0, ',', '"', '');
            $first = array_combine($headers, fgetcsv($stream, 0, ',', '"', ''));
            $second = array_combine($headers, fgetcsv($stream, 0, ',', '"', ''));
            $this->assertFalse(fgetcsv($stream, 0, ',', '"', ''));
            fclose($stream);

            $this->assertSame('CSV-TAGGED', $first['Application Code']);
            $this->assertSame('Dela Cruz, Jr.', $first['Last Name']);
            $this->assertSame('synthetic@example.test', $first['Email']);
            $this->assertSame('09123456789', $first['Phone Number']);
            $this->assertSame('Synthetic School (123456)', $first['Station/Unit']);
            $this->assertSame('SSC Completed/DSC Pending', $first['Status']);
            $this->assertSame('CSV-DIVISION', $second['Application Code']);
            $this->assertSame('Division', $second['Station/Unit']);
            $this->assertSame("'=1+1", $second['First Name']);
            $this->assertSame('Not assessed yet', $second['Status']);
        } finally {
            DB::purge('mysql_2');
            config(['database.connections.mysql_2' => $original]);
        }
    }

    public function test_guest_and_applicant_without_staff_role_cannot_download(): void
    {
        $url = route('admin.applications.vacancy.show.tagged.export', $this->vacancy());
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertRedirect(route('login'));
    }
}
