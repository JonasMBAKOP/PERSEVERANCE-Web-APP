<?php

namespace Tests\Feature;

use App\Jobs\GenerateBulkDocumentExport;
use App\Models\AcademicYear;
use App\Models\BulkDocumentExport;
use App\Models\ClassGroup;
use App\Models\Level;
use App\Models\SchoolSetting;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BulkDocumentExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulletins_and_booklets_are_queued_and_show_progress(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Queue::fake();

        $user = User::factory()->create();
        $user->assignRole('super-admin');
        Storage::fake('public');
        $image = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jKs8AAAAASUVORK5CYII=',
            true
        );
        $this->assertNotFalse($image);
        Storage::disk('public')->put('school/logo.png', $image);
        Storage::disk('public')->put('students/photos/student.png', $image);
        SchoolSetting::instance()->update(['logo' => 'school/logo.png']);
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $section = Section::factory()->create();
        $level = Level::factory()->create(['section_id' => $section->id]);
        $class = ClassGroup::factory()->create([
            'academic_year_id' => $year->id,
            'level_id' => $level->id,
            'name' => 'Bulk Export Class',
        ]);
        $student = Student::factory()->create(['photo' => 'students/photos/student.png']);
        StudentEnrollment::factory()->create([
            'student_id' => $student->id,
            'academic_year_id' => $year->id,
            'class_group_id' => $class->id,
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ]);

        $bulletinResponse = $this->actingAs($user)->post(route('bulletins.bulk-pdf'), [
            'class_group_id' => $class->id,
            'type' => 'annuel',
        ]);

        $bulletinResponse->assertOk()->assertViewIs('bulk-exports.progress');
        $bulletinExport = BulkDocumentExport::where('document_type', 'bulletins')->firstOrFail();
        $this->assertSame('queued', $bulletinExport->status);
        Queue::assertPushedOn('documents', GenerateBulkDocumentExport::class, fn ($job) =>
            $job->exportId === $bulletinExport->id
        );

        $livretResponse = $this->post(route('livrets.bulk'), [
            'class_group_id' => $class->id,
        ]);

        $livretResponse->assertOk()->assertViewIs('bulk-exports.progress');
        $livretExport = BulkDocumentExport::where('document_type', 'livrets')->firstOrFail();
        $this->assertSame('queued', $livretExport->status);
        Queue::assertPushedOn('documents', GenerateBulkDocumentExport::class, fn ($job) =>
            $job->exportId === $livretExport->id
        );

        $this->get(route('bulk-exports.status', $bulletinExport))
            ->assertOk()
            ->assertJsonPath('status', 'queued')
            ->assertJsonPath('total', 1);

        Storage::fake('local');
        (new GenerateBulkDocumentExport($bulletinExport->id))->handle();
        $bulletinExport->refresh();
        $this->assertSame('completed', $bulletinExport->status);
        Storage::disk('local')->assertExists($bulletinExport->output_path);
        $bulletinHtml = Storage::disk('local')->get($bulletinExport->output_path);
        $this->assertStringContainsString('BULLETIN', $bulletinHtml);
        $this->assertSame(2, substr_count($bulletinHtml, 'data:image/png;base64,'));
        $this->get(route('bulk-exports.open', $bulletinExport))
            ->assertOk()
            ->assertHeader('cache-control', 'no-store, private');
        $anotherUser = User::factory()->create();
        $this->actingAs($anotherUser)
            ->get(route('bulk-exports.open', $bulletinExport))
            ->assertNotFound();

        (new GenerateBulkDocumentExport($livretExport->id))->handle();
        $livretExport->refresh();
        $this->assertSame('completed', $livretExport->status);
        Storage::disk('local')->assertExists($livretExport->output_path);
        $this->assertStringContainsString(
            'Livret',
            Storage::disk('local')->get($livretExport->output_path)
        );
    }
}