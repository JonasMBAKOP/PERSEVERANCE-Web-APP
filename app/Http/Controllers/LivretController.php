<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\AppreciationScale;
use App\Jobs\GenerateBulkDocumentExport;
use App\Models\BulkDocumentExport;
use App\Models\ClassGroup;
use App\Models\Grade;
use App\Models\Sequence;
use App\Models\Staff;
use App\Models\StudentEnrollment;
use App\Models\Trimester;
use App\Services\GradeCalculationService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class LivretController extends Controller
{
    private array $livretContexts = [];

    private array $classAnnualSubjectGradesCache = [];

    private array $classYearAverageMaps = [];

    public function __construct(
        private GradeCalculationService $calc
    ) {}

    // ── APERÇU (HTML) ─────────────────────────────────────────────────────
    public function show(Request $request, StudentEnrollment $enrollment)
    {
        $data = $this->buildLivretData($enrollment);
        return view('livrets.show', $data);
    }

    // ── GÉNÉRATION EN MASSE ────────────────────────────────────────────────
    public function bulk(Request $request)
    {
        set_time_limit(300);
        $classGroupId = $request->integer('class_group_id');
        abort_if(! $classGroupId, 422, 'Aucune classe sélectionnée.');

        $classGroup = ClassGroup::with(['level.section', 'academicYear'])
            ->findOrFail($classGroupId);

        $enrollmentQuery = StudentEnrollment::where([
            'class_group_id'   => $classGroup->id,
            'academic_year_id' => $classGroup->academic_year_id,
            'status'           => 'active',
        ]);

        if ($request->filled('student_ids')) {
            $studentIds = $request->input('student_ids');
            abort_unless(is_array($studentIds), 422, 'La sélection des élèves est invalide.');
            $enrollmentQuery->whereIn('id', $studentIds);
        }

        $totalStudents = $enrollmentQuery->count();
        abort_if($totalStudents === 0, 404, 'Aucun élève trouvé.');

        $export = BulkDocumentExport::create([
            'user_id' => auth()->id(),
            'class_group_id' => $classGroup->id,
            'document_type' => 'livrets',
            'student_ids' => $request->filled('student_ids')
                ? array_map('intval', $request->input('student_ids'))
                : null,
            'total_students' => $totalStudents,
            'status' => 'queued',
        ]);

        GenerateBulkDocumentExport::dispatch($export->id)->onQueue('documents');

        return view('bulk-exports.progress', compact('export'));
    }

    // ── CONSTRUCTION DES DONNÉES ──────────────────────────────────────────
    public function buildLivretData(StudentEnrollment $enrollment): array
    {
        $enrollment->loadMissing([
            'student',
            'classGroup.level.section',
            'classGroup.academicYear',
            'classGroup.titularStaff',
            'academicYear',
        ]);

        $classGroup   = $enrollment->classGroup;
        $academicYear = $classGroup->academicYear ?? $enrollment->academicYear;
        $context = $this->livretContext($classGroup, $academicYear);
        $school = $context['school'];
        $phones = $context['phones'];
        $agreements = $context['agreements'];
        $principalName = $context['principalName'];
        $trimesters = $context['trimesters'];
        $headerCols = $context['headerCols'];
        $allEnrollments = $context['allEnrollments'];
        $classSubjects = $context['classSubjects'];
        $enrollmentGrades = $this->calc->gradesForStudentEnrollment($enrollment);

        // Construction des lignes par matière
        $groupedDetails = $classSubjects->groupBy(fn($cs) => $cs->subject?->category?->name_fr ?? 'AUTRES MATIÈRES');

        $subjectRows = $groupedDetails->map(function ($catSubjects, $catName) use (
            $enrollment, $enrollmentGrades, $trimesters, $allEnrollments, $headerCols, $classGroup, $academicYear
        ) {
            return $catSubjects->map(function ($cs) use (
                $enrollment, $enrollmentGrades, $trimesters, $allEnrollments, $headerCols, $catName, $classGroup, $academicYear
            ) {
                // Calculer la valeur pour chaque colonne
                $colValues = [];
                $trimAvgs  = [];

                foreach ($trimesters as $trimester) {
                    $sequences = $trimester->sequences;

                    // Notes séquentielles
                    foreach ($sequences as $seq) {
                        $grade = $enrollmentGrades->first(fn (Grade $item) =>
                            (int) $item->class_subject_id === (int) $cs->id
                            && (int) $item->sequence_id === (int) $seq->id
                        );

                        if ($grade && $grade->is_absent) {
                            $colValues[$seq->id] = 'ABS';
                        } elseif ($grade && $grade->grade !== null) {
                            $colValues[$seq->id] = round((float)$grade->grade, 2);
                        } else {
                            $colValues[$seq->id] = null;
                        }
                    }

                    // Moyenne trimestrielle de la matière
                    $trimAvg = $this->calc->calculateTrimesterSubjectGrade(
                        $enrollment->id, $cs->id, $sequences
                    );
                    $colValues['trim_' . $trimester->id] = $trimAvg;
                    $trimAvgs[]                          = $trimAvg;
                }

                // Moyenne annuelle de la matière
                $validTrimAvgs = array_filter($trimAvgs, fn($v) => $v !== null);
                $annualAvg = count($validTrimAvgs) > 0
                    ? round(array_sum($validTrimAvgs) / count($validTrimAvgs), 2)
                    : null;
                $colValues['annual'] = $annualAvg;

                // Statistiques classe pour la moyenne annuelle
                $classAnnualGrades = $this->classAnnualSubjectGrades(
                    $classGroup,
                    $academicYear,
                    $cs,
                    $trimesters,
                    $allEnrollments
                );

                return [
                    'subject'      => $cs->subject,
                    'coefficient'  => $cs->coefficient,
                    'col_values'   => $colValues,
                    'annual_avg'   => $annualAvg,
                    'min'          => $classAnnualGrades->min(),
                    'max'          => $classAnnualGrades->max(),
                    'appreciation' => $annualAvg !== null
                        ? \App\Models\AppreciationScale::forGrade($annualAvg)
                        : null,
                ];
            })->values();
        });

        // Totaux par trimestre et annuel (pour la ligne TOTAL A+B+C)
        $footerValues = [];
        $footerRanks = [];
        $footerMentions = [];

        foreach ($trimesters as $trimester) {
            foreach ($trimester->sequences as $seq) {
                $seqAvg = $this->calc->sequenceAverage($enrollment, $seq);
                $footerValues[$seq->id] = $seqAvg;
                $footerRanks[$seq->id] = $this->calc->classRank($classGroup, $enrollment, $seq)['rank'];
                $footerMentions[$seq->id] = $seqAvg !== null ? AppreciationScale::forGrade($seqAvg) : null;
            }
            $trimAvg = $this->calc->trimesterAverage($enrollment, $trimester);
            $footerValues['trim_' . $trimester->id] = $trimAvg;
            $footerRanks['trim_' . $trimester->id] = $this->calc->trimesterRank($classGroup, $enrollment, $trimester)['rank'];
            $footerMentions['trim_' . $trimester->id] = $trimAvg !== null ? AppreciationScale::forGrade($trimAvg) : null;
        }

        $footerValues['annual'] = $this->calc->yearAverage($enrollment);
        $footerMentions['annual'] = $footerValues['annual'] !== null ? AppreciationScale::forGrade($footerValues['annual']) : null;

        // Rang annuel
        $yearAverageKey = $classGroup->id . ':' . $academicYear->id;
        if (! array_key_exists($yearAverageKey, $this->classYearAverageMaps)) {
            $this->classYearAverageMaps[$yearAverageKey] = $allEnrollments->map(fn ($item) => [
                'id' => $item->id,
                'avg' => $this->calc->yearAverage($item),
            ])->filter(fn ($row) => $row['avg'] !== null)->sortByDesc('avg')->values();
        }
        $yearAvgMap = $this->classYearAverageMaps[$yearAverageKey];
        $yearRankIdx = $yearAvgMap->search(fn($a) => $a['id'] === $enrollment->id);
        $yearRank    = $yearRankIdx !== false ? $yearRankIdx + 1 : null;

        $classSize = $allEnrollments->count();

        $classYearAvg = $yearAvgMap->avg('avg');

        // Absences sur toute l'année
        $absences = $this->absenceTotalsForYear($enrollment);

        // Photo élève
        $studentPhoto = $this->studentPhotoPath($enrollment->student, false);

        // Contact parent
        $parentContacts = $this->buildParentContactLines($enrollment->student);

        return [
            'enrollment'     => $enrollment,
            'classGroup'     => $classGroup,
            'school'         => $school,
            'phones'         => $phones,
            'agreements'     => $agreements,
            'principalName'  => $principalName,
            'academicYear'   => $academicYear,
            'trimesters'     => $trimesters,
            'headerCols'     => $headerCols,
            'groupedDetails' => $subjectRows,
            'footerValues'   => $footerValues,
            'footerRanks'    => $footerRanks,
            'footerMentions' => $footerMentions,
            'yearAverage'    => $footerValues['annual'],
            'yearRank'       => $yearRank,
            'yearMention'    => $footerMentions['annual'],
            'classSize'      => $classSize,
            'classYearAvg'   => $classYearAvg ? round($classYearAvg, 2) : null,
            'isRepeating'    => $enrollment->is_repeating ?? false,
            'absences'       => $absences,
            'studentPhoto'   => $studentPhoto,
            'parentContacts' => $parentContacts,
        ];
    }

    private function livretContext(ClassGroup $classGroup, AcademicYear $academicYear): array
    {
        $key = $classGroup->id . ':' . $academicYear->id;
        if (array_key_exists($key, $this->livretContexts)) {
            return $this->livretContexts[$key];
        }

        $trimesters = $this->calc->trimestersForAcademicYear((int) $academicYear->id);
        $headerCols = [];
        foreach ($trimesters as $trimester) {
            foreach ($trimester->sequences as $sequence) {
                $headerCols[] = [
                    'label' => strtoupper($sequence->label),
                    'type' => 'seq',
                    'seq_id' => $sequence->id,
                    'trim_id' => $trimester->id,
                ];
            }
            $headerCols[] = [
                'label' => 'TRIM ' . $trimester->number,
                'type' => 'trim',
                'seq_id' => null,
                'trim_id' => $trimester->id,
            ];
        }
        $headerCols[] = ['label' => 'ANNUELLE', 'type' => 'annual', 'seq_id' => null, 'trim_id' => null];

        $principalName = Staff::whereHas('positions', fn ($query) =>
            $query->where('position', 'directeur')
        )->first()?->full_name;
        if (! $principalName) {
            $principalName = Staff::whereHas('positions', fn ($query) =>
                $query->where('position', 'prefet_des_etudes')
            )->first()?->full_name ?? '—';
        }

        return $this->livretContexts[$key] = [
            'school' => \App\Models\SchoolSetting::instance(),
            'phones' => \App\Models\SchoolPhone::orderByDesc('is_primary')->get(),
            'agreements' => \App\Models\SchoolAgreement::orderBy('cycle')->get(),
            'principalName' => $principalName,
            'trimesters' => $trimesters,
            'headerCols' => $headerCols,
            'classSubjects' => $this->calc->classSubjectsForGroup($classGroup),
            'allEnrollments' => $this->calc->enrollmentsForClassGroup($classGroup),
        ];
    }

    private function classAnnualSubjectGrades(
        ClassGroup $classGroup,
        AcademicYear $academicYear,
        $classSubject,
        Collection $trimesters,
        Collection $allEnrollments
    ): Collection {
        $key = $classGroup->id . ':' . $academicYear->id . ':' . $classSubject->id;

        return $this->classAnnualSubjectGradesCache[$key] ??= $allEnrollments
            ->map(function (StudentEnrollment $item) use ($classSubject, $trimesters) {
                $trimesterAverages = [];
                foreach ($trimesters as $trimester) {
                    $average = $this->calc->calculateTrimesterSubjectGrade(
                        (int) $item->id,
                        (int) $classSubject->id,
                        $trimester->sequences
                    );
                    if ($average !== null) {
                        $trimesterAverages[] = $average;
                    }
                }

                return count($trimesterAverages) > 0
                    ? round(array_sum($trimesterAverages) / count($trimesterAverages), 2)
                    : null;
            })
            ->filter(fn ($grade) => $grade !== null)
            ->values();
    }

    private function absenceTotalsForYear(StudentEnrollment $enrollment): array
    {
        $absences = \App\Models\Absence::where('student_enrollment_id', $enrollment->id)->get();
        return [
            'justified'   => (float)$absences->where('is_justified', true)->sum('hours'),
            'unjustified' => (float)$absences->where('is_justified', false)->sum('hours'),
            'total'       => (float)$absences->sum('hours'),
        ];
    }

    private function studentPhotoPath($student, bool $forPdf = false): ?string
    {
        if ($student->photo) {
            if ($forPdf) {
                $storagePath = public_path('storage/' . ltrim($student->photo, '/'));
                if (file_exists($storagePath)) {
                    return 'file://' . str_replace('\\', '/', $storagePath);
                }
            }

            return asset('storage/' . ltrim($student->photo, '/'));
        }

        if ($forPdf) {
            $default = public_path('images/default-avatar.png');
            if (file_exists($default)) {
                return 'file://' . str_replace('\\', '/', $default);
            }
        }

        return asset('images/default-avatar.png');
    }

    private function buildParentContactLines($student): string
    {
        $lines = [];
        if ($student->father_name || $student->father_phone) {
            $lines[] = 'Père : ' . trim($student->father_name . ' ' . ($student->father_phone ? '(' . $student->father_phone . ')' : ''));
        }
        if ($student->mother_name || $student->mother_phone) {
            $lines[] = 'Mère : ' . trim($student->mother_name . ' ' . ($student->mother_phone ? '(' . $student->mother_phone . ')' : ''));
        }
        if ($student->guardian_name || $student->guardian_phone) {
            $lines[] = 'Tuteur : ' . trim($student->guardian_name . ' ' . ($student->guardian_phone ? '(' . $student->guardian_phone . ')' : ''));
        }
        return count($lines) > 0 ? implode(' · ', $lines) : '—';
    }
}
