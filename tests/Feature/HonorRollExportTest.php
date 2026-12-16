<?php

namespace Tests\Feature;

use App\Http\Controllers\BulletinController;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\ClassSubject;
use App\Models\Grade;
use App\Models\Level;
use App\Models\SchoolSetting;
use App\Models\Section;
use App\Models\Sequence;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\Subject;
use App\Models\SubjectCategory;
use App\Models\Trimester;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HonorRollExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_honor_rolls_are_eligible_individually_and_render_synchronously_in_merit_order(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Queue::fake();
        Storage::fake('public');

        $image = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jKs8AAAAASUVORK5CYII=',
            true
        );
        $this->assertNotFalse($image);
        Storage::disk('public')->put('school/logo.png', $image);
        Storage::disk('public')->put('school/seal.png', $image);
        Storage::disk('public')->put('students/photos/student.png', $image);
        SchoolSetting::instance()->update([
            'full_name' => 'École de test francophone',
            'full_name_en' => 'Perseverance English Academy',
            'logo' => 'school/logo.png',
            'motto' => 'Devise française',
            'motto_en' => 'Work and peace',
            'signature_seal' => 'school/seal.png',
        ]);

        $user = User::factory()->create();
        $user->assignRole('super-admin');
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $section = Section::factory()->create(['language' => 'fr']);
        $level = Level::factory()->create(['section_id' => $section->id]);
        $class = ClassGroup::factory()->create([
            'academic_year_id' => $year->id,
            'level_id' => $level->id,
            'name' => 'Honor Roll Class',
        ]);
        $trimester = Trimester::create([
            'academic_year_id' => $year->id,
            'number' => 1,
            'label' => 'Trimestre 1',
        ]);
        $sequence = Sequence::create([
            'academic_year_id' => $year->id,
            'trimester_id' => $trimester->id,
            'number' => 1,
            'label' => 'Séquence 1',
        ]);
        $category = SubjectCategory::factory()->create(['section_id' => $section->id]);
        $subject = Subject::create([
            'subject_category_id' => $category->id,
            'code' => 'HONOR',
            'name_fr' => 'Matière de test',
            'type' => 'general',
        ]);
        $classSubject = ClassSubject::create([
            'class_group_id' => $class->id,
            'subject_id' => $subject->id,
            'coefficient' => 1,
            'is_active' => true,
        ]);

        $minimum = BulletinController::HONOR_ROLL_MINIMUM;
        $studentsAndGrades = [
            ['name' => 'Premier', 'grade' => $minimum + 4],
            ['name' => 'AuSeuil', 'grade' => $minimum],
            ['name' => 'SousSeuil', 'grade' => $minimum - 0.01],
        ];
        $enrollmentIds = [];
        foreach ($studentsAndGrades as $studentData) {
            $student = Student::factory()->create([
                'first_name' => 'Élève',
                'last_name' => $studentData['name'],
                'photo' => 'students/photos/student.png',
            ]);
            $enrollment = StudentEnrollment::factory()->create([
                'student_id' => $student->id,
                'academic_year_id' => $year->id,
                'class_group_id' => $class->id,
                'status' => StudentEnrollment::STATUS_ACTIVE,
            ]);
            $enrollmentIds[$studentData['name']] = $enrollment->id;
            Grade::create([
                'student_enrollment_id' => $enrollment->id,
                'class_subject_id' => $classSubject->id,
                'sequence_id' => $sequence->id,
                'grade' => $studentData['grade'],
            ]);
        }

        $this->actingAs($user)
            ->get(route('bulletins.index'))
            ->assertOk()
            ->assertSee(route('bulletins.bulk-honor-rolls'), false)
            ->assertSee('Bulletin individuel')
            ->assertSee("'/bulletins/' + s.id + '?type='", false)
            ->assertSee('/bulletins/\' + s.id + \'/honor-roll?type=', false)
            ->assertSee('!s.honor_roll_eligible')
            ->assertSee('Tableau d’honneur')
            ->assertSee('Générer tous les Bulletins')
            ->assertSee('Envoyer les bulletins par WhatsApp')
            ->assertSee('Générer tous les Livrets');

        $studentsResponse = $this->get(route('bulletins.api.students') . '?' . http_build_query([
            'class_id' => $class->id,
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]));
        $studentsResponse->assertOk()->assertJsonPath('honor_roll_count', 2);
        $studentsById = collect($studentsResponse->json('students'))->keyBy('id');
        $this->assertTrue($studentsById[$enrollmentIds['Premier']]['honor_roll_eligible']);
        $this->assertTrue($studentsById[$enrollmentIds['AuSeuil']]['honor_roll_eligible']);
        $this->assertFalse($studentsById[$enrollmentIds['SousSeuil']]['honor_roll_eligible']);
        foreach ([
            ['type' => 'trimestriel', 'trimester_id' => $trimester->id],
            ['type' => 'annuel'],
        ] as $period) {
            $periodResponse = $this->get(route('bulletins.api.students') . '?' . http_build_query([
                'class_id' => $class->id,
            ] + $period));
            $periodResponse->assertOk()->assertJsonPath('honor_roll_count', 2);
        }

        $this->get(route('bulletins.honor-roll', $enrollmentIds['AuSeuil']) . '?' . http_build_query([
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]))
            ->assertOk()
            ->assertSee('TABLEAU D’HONNEUR')
            ->assertSee('AUSEUIL')
            ->assertSee('Inscrit(e) Au')
            ->assertSee('pour la période de')
            ->assertSee('class="honor-value">Séquence 1</span>', false)
            ->assertSee('honor-frame-top')
            ->assertSee('class="honor-seal"', false)
            ->assertSee('margin-top: 1rem;', false)
            ->assertSee('font-size: 25pt;', false)
            ->assertSee('2e');
        $this->get(route('bulletins.honor-roll', $enrollmentIds['SousSeuil']) . '?' . http_build_query([
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]))->assertNotFound();

        $response = $this->post(route('bulletins.bulk-honor-rolls'), [
            'class_group_id' => $class->id,
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]);
        $response->assertOk()->assertViewIs('honor-rolls.bulk-print');

        $html = $response->getContent();
        $this->assertSame(2, substr_count($html, 'class="honor-certificate"'));
        $this->assertStringContainsString('École de test francophone', $html);
        $this->assertStringContainsString('Devise française', $html);
        $this->assertStringContainsString('PREMIER', $html);
        $this->assertStringContainsString('AUSEUIL', $html);
        $this->assertStringNotContainsString('SOUSSEUIL', $html);
        $this->assertLessThan(strpos($html, 'AUSEUIL'), strpos($html, 'PREMIER'));
        $this->assertStringContainsString('size: A4 portrait', $html);
        $this->assertStringContainsString('.honor-certificate:nth-of-type(even)', $html);
        $this->assertSame(6, substr_count($html, 'data:image/png;base64,'));
        $this->assertStringContainsString('Inscrit(e) Au', $html);
        $this->assertStringContainsString('pour la période de', $html);
        $this->assertStringContainsString('honor-year-value', $html);
        $this->assertStringContainsString('class="honor-value">Séquence 1</span>', $html);
        $this->assertStringContainsString('linear-gradient(135deg, #F0F7F1 0%, #FFF7EF 50%, #F3F8F2 100%)', $html);
        $this->assertStringContainsString('rgba(26, 92, 42, 0.16)', $html);
        $this->assertStringContainsString('rgba(232, 119, 34, 0.16)', $html);
        $this->assertStringContainsString('width: 60mm;', $html);
        $this->assertStringContainsString('height: 60mm;', $html);
        $this->assertStringContainsString('bottom: 8mm;', $html);
        $this->assertStringContainsString('width: 44mm;', $html);
        $this->assertStringContainsString('font-size: 12pt;', $html);
        $this->assertStringContainsString('font-weight: 800;', $html);
        $this->assertStringContainsString('font-weight: 900;', $html);
        $this->assertStringContainsString('border: 2px solid #000;', $html);
        $this->assertStringContainsString('-webkit-text-stroke: 0.5px #000;', $html);
        $this->assertStringContainsString('max-width: 760px', $html);
        $this->assertStringContainsString('honor-frame-top', $html);
        $this->assertStringContainsString('margin-top: 1rem;', $html);
        $this->assertStringContainsString('font-size: 25pt;', $html);
        $this->assertStringContainsString('✿', $html);
        $this->assertStringContainsString('✥', $html);
        $this->assertStringNotContainsString('honor-principal-name', $html);
        $this->assertStringNotContainsString('repeating-linear-gradient', $html);
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('bulk_document_exports', 0);

        $selectedResponse = $this->post(route('bulletins.bulk-honor-rolls'), [
            'class_group_id' => $class->id,
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
            'student_ids' => [$enrollmentIds['AuSeuil']],
        ]);
        $selectedResponse->assertOk()->assertViewIs('honor-rolls.bulk-print');
        $this->assertSame(1, substr_count($selectedResponse->getContent(), 'class="honor-certificate"'));
        $selectedResponse->assertSee('2e');

        SchoolSetting::instance()->update(['signature_seal' => null]);
        $this->get(route('bulletins.honor-roll', $enrollmentIds['AuSeuil']) . '?' . http_build_query([
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]))
            ->assertOk()
            ->assertSee('Emplacement du cachet de l’établissement');

        $section->update(['language' => 'en']);
        $englishIndividualResponse = $this->get(route('bulletins.honor-roll', $enrollmentIds['AuSeuil']) . '?' . http_build_query([
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]));
        $englishIndividualResponse
            ->assertOk()
            ->assertSee('HONOR ROLL')
            ->assertSee('Perseverance English Academy')
            ->assertSee('Work and peace')
            ->assertSee('Awarded for')
            ->assertSee('From the class of')
            ->assertSee('achieved an average of')
            ->assertSee('ranked ')
            ->assertSee('2nd')
            ->assertSee('in the class')
            ->assertSee('for the period of')
            ->assertSee('Sequence 1')
            ->assertSee('in the academic year')
            ->assertSee('CONGRATULATIONS')
            ->assertSee('THE DIRECTION')
            ->assertSee('<html lang="en">', false)
            ->assertSee('Print / Save as PDF')
            ->assertSee('Close')
            ->assertDontSee('FÉLICITATIONS')
            ->assertDontSee('Séquence');

        $englishBulkResponse = $this->post(route('bulletins.bulk-honor-rolls'), [
            'class_group_id' => $class->id,
            'type' => 'sequentiel',
            'sequence_id' => $sequence->id,
        ]);
        $englishBulkResponse
            ->assertOk()
            ->assertSee('HONOR ROLL')
            ->assertSee('Perseverance English Academy')
            ->assertSee('Work and peace')
            ->assertSee('<html lang="en">', false)
            ->assertSee('Sequence 1')
            ->assertSee('CONGRATULATIONS')
            ->assertSee('THE DIRECTION')
            ->assertDontSee('TABLEAU D’HONNEUR');

        $this->get(route('bulletins.honor-roll', $enrollmentIds['AuSeuil']) . '?' . http_build_query([
            'type' => 'trimestriel',
            'trimester_id' => $trimester->id,
        ]))
            ->assertOk()
            ->assertSee('Term 1')
            ->assertDontSee('Trimestre 1');

        $this->get(route('bulletins.honor-roll', $enrollmentIds['AuSeuil']) . '?' . http_build_query([
            'type' => 'annuel',
        ]))
            ->assertOk()
            ->assertSee('at the end of the academic year')
            ->assertDontSee('Année');
    }
}
