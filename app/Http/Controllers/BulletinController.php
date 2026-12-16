<?php

namespace App\Http\Controllers;

use App\Http\Requests\GenerateBulletinRequest;
use App\Jobs\GenerateBulkDocumentExport;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\BulkDocumentExport;
use App\Models\BulletinReport;
use App\Models\BulletinSubjectDetail;
use App\Models\ClassGroup;
use App\Models\CouncilDecision;
use App\Models\Distinction;
use App\Models\Grade;
use App\Models\Sequence;
use App\Models\StudentEnrollment;
use App\Models\Trimester;
use App\Models\Staff;
use App\Services\GradeCalculationService;
use App\Support\InlineImage;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class BulletinController extends Controller
{
    private ?array $commonDocumentData = null;

    private array $classSizes = [];

    private array $classSubjectStatisticsCache = [];

    private array $sequencesById = [];

    private array $councilDecisionsByLevel = [];

    private ?array $inlineSchoolImagesCache = null;

    public const HONOR_ROLL_MINIMUM = 14;

    public const ENCOURAGEMENT_MINIMUM = 14;

    public const CONGRATULATIONS_MINIMUM = 15;

    public function __construct(
        private GradeCalculationService $calc
    ) {
        /** @var User $user */
        $user = Auth::user();
        if ($user?->isTeacherOnly()) {
            abort(403);
        }
    }

    // ── PAGE DE SÉLECTION ─────────────────────────────────────────────────
    public function index(Request $request)
    {
        $activeYear = AcademicYear::active();

        $sections = \App\Models\Section::orderBy('id')->get();

        $classes = $activeYear
            ? ClassGroup::where('academic_year_id', $activeYear->id)
                ->with('level.section')
                ->withCount(['studentEnrollments as enrolled' => fn($q) =>
                    $q->where('status', 'active')
                ])
                ->orderBy('name')->get()
            : collect();

        $sequences  = $activeYear
            ? Sequence::where('academic_year_id', $activeYear->id)
                ->with('trimester')->orderBy('number')->get()
            : collect();

        $trimesters = $activeYear
            ? Trimester::where('academic_year_id', $activeYear->id)
                ->orderBy('number')->get()
            : collect();

        return view('bulletins.index', compact(
            'activeYear', 'sections', 'classes', 'sequences', 'trimesters'
        ));
    }

    // ── APERÇU D'UN BULLETIN (HTML) ────────────────────────────────────────
    public function show(Request $request, StudentEnrollment $enrollment)
    {
        $type        = $request->input('type', 'sequentiel');
        $sequenceId  = $request->input('sequence_id');
        $trimesterId = $request->input('trimester_id');

        $bulletinData = $this->buildBulletinData(
            $enrollment, $type, $sequenceId, $trimesterId, false
        );

        return view('bulletins.show', $bulletinData);
    }

    // ── GÉNÉRATION PDF INDIVIDUELLE ─────────────────────────────────────────
    public function pdf(Request $request, StudentEnrollment $enrollment)
    {
        $type        = $request->input('type', 'sequentiel');
        $sequenceId  = $request->input('sequence_id');
        $trimesterId = $request->input('trimester_id');

        $data = $this->buildBulletinData(
            $enrollment, $type, $sequenceId, $trimesterId, true
        );

        $pdf = Pdf::loadView('bulletins.pdf', $data)
                  ->setPaper('a4', 'portrait');

        $filename = 'bulletin-'
            . str_replace(' ', '-', $enrollment->student->full_name)
            . '-' . $data['periodLabel'] . '.pdf';

        return $pdf->download($filename);
    }

    public function signedPdf(Request $request, StudentEnrollment $enrollment)
    {
        if (! $request->hasValidSignature()) {
            abort(403);
        }

        return $this->pdf($request, $enrollment);
    }

    // ── GÉNÉRATION EN MASSE (CLASSE ENTIÈRE) ───────────────────────────────
    public function bulkPdf(GenerateBulletinRequest $request)
    {
        return $this->queueBulkExport($request, 'bulletins');
    }

    public function bulkHonorRolls(GenerateBulletinRequest $request)
    {
        set_time_limit(1800);

        $classGroup = ClassGroup::with(['level.section', 'academicYear'])
            ->findOrFail($request->class_group_id);
        $enrollmentQuery = StudentEnrollment::where([
            'class_group_id' => $classGroup->id,
            'academic_year_id' => $classGroup->academic_year_id,
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ])->with(['student', 'classGroup.level.section']);

        $enrollments = $enrollmentQuery->get();
        if ($enrollments->isEmpty()) {
            return back()->with('error', 'Aucun élève actif n’a été trouvé dans cette classe.');
        }

        $selectedEnrollmentIds = $request->filled('student_ids')
            ? array_map('intval', $request->input('student_ids'))
            : null;
        $rows = $this->averageRowsByMerit(
            $enrollments,
            $classGroup,
            (string) $request->type,
            $request->sequence_id ? (int) $request->sequence_id : null,
            $request->trimester_id ? (int) $request->trimester_id : null
        )->values()->map(fn (array $row, int $index) => $row + ['rank' => $index + 1]);

        $eligibleRows = $rows
            ->filter(fn (array $row) => $row['average'] !== null
                && $row['average'] >= self::HONOR_ROLL_MINIMUM
                && ($selectedEnrollmentIds === null
                    || in_array((int) $row['enrollment']->id, $selectedEnrollmentIds, true)))
            ->values();
        $periodLabel = $this->honorRollPeriodLabel(
            $classGroup,
            (string) $request->type,
            $request->sequence_id ? (int) $request->sequence_id : null,
            $request->trimester_id ? (int) $request->trimester_id : null
        );
        $school = \App\Models\SchoolSetting::instance();
        $principalName = $this->principalName();
        $certificates = $eligibleRows->map(fn (array $row) => $this->honorRollCertificateData(
            $row['enrollment'],
            (float) $row['average'],
            (int) $row['rank'],
            (string) $request->type,
            $periodLabel,
            $school,
            $principalName
        ));

        return view('honor-rolls.bulk-print', [
            'certificates' => $certificates,
            'isAnglophone' => $classGroup->level?->section?->isAnglophone() ?? false,
            'emptyMessage' => $certificates->isEmpty()
                ? (($classGroup->level?->section?->isAnglophone() ?? false)
                    ? 'No selected student meets the honor roll threshold (minimum average: '
                        . number_format(self::HONOR_ROLL_MINIMUM, 2, '.', ',') . '/20).'
                    : 'Aucun élève sélectionné ne remplit la condition du tableau d’honneur (moyenne minimale de '
                        . number_format(self::HONOR_ROLL_MINIMUM, 2, ',', ' ') . '/20).')
                : null,
        ]);
    }

    public function honorRoll(Request $request, StudentEnrollment $enrollment)
    {
        $type = (string) $request->input('type', 'sequentiel');
        abort_unless(in_array($type, ['sequentiel', 'trimestriel', 'annuel'], true), 404);

        $enrollment->loadMissing([
            'student',
            'classGroup.level.section',
            'classGroup.academicYear',
        ]);
        abort_unless($enrollment->isActive(), 404);
        $classGroup = $enrollment->classGroup;

        $sequenceId = $request->integer('sequence_id') ?: null;
        $trimesterId = $request->integer('trimester_id') ?: null;
        $enrollments = StudentEnrollment::where([
            'class_group_id' => $classGroup->id,
            'academic_year_id' => $classGroup->academic_year_id,
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ])->with(['student', 'classGroup.level.section'])->get();
        $rows = $this->averageRowsByMerit($enrollments, $classGroup, $type, $sequenceId, $trimesterId);
        $rankedRows = $rows->values()->map(fn (array $row, int $index) => $row + ['rank' => $index + 1]);
        $row = $rankedRows->first(
            fn (array $item) => (int) $item['enrollment']->id === (int) $enrollment->id
        );
        abort_unless(
            $row && $row['average'] !== null && $row['average'] >= self::HONOR_ROLL_MINIMUM,
            404
        );

        $periodLabel = $this->honorRollPeriodLabel($classGroup, $type, $sequenceId, $trimesterId);
        $certificate = $this->honorRollCertificateData(
            $enrollment,
            (float) $row['average'],
            (int) $row['rank'],
            $type,
            $periodLabel,
            \App\Models\SchoolSetting::instance(),
            $this->principalName()
        );

        return view('honor-rolls.bulk-print', [
            'certificates' => collect([$certificate]),
            'isAnglophone' => $classGroup->level?->section?->isAnglophone() ?? false,
            'emptyMessage' => null,
        ]);
    }

    private function queueBulkExport(GenerateBulletinRequest $request, string $documentType)
    {
        set_time_limit(300);
        $classGroup = ClassGroup::with('level.section')
            ->findOrFail($request->class_group_id);

        $enrollmentQuery = StudentEnrollment::where([
            'class_group_id'   => $classGroup->id,
            'academic_year_id' => $classGroup->academic_year_id,
            'status'           => 'active',
        ]);

        if ($request->filled('student_ids')) {
            $enrollmentQuery->whereIn('id', $request->input('student_ids'));
        }

        $totalStudents = $enrollmentQuery->count();
        if ($totalStudents === 0) {
            return back()->with('error', 'Aucun élève sélectionné.');
        }

        $export = BulkDocumentExport::create([
            'user_id' => Auth::id(),
            'class_group_id' => $classGroup->id,
            'document_type' => $documentType,
            'period_type' => $request->type,
            'sequence_id' => $request->sequence_id,
            'trimester_id' => $request->trimester_id,
            'student_ids' => $request->filled('student_ids')
                ? array_map('intval', $request->input('student_ids'))
                : null,
            'total_students' => $totalStudents,
            'status' => 'queued',
        ]);

        GenerateBulkDocumentExport::dispatch($export->id)->onQueue('documents');

        return view('bulk-exports.progress', compact('export'));
    }

    private function getSequenceOfficialTitle(string $label): string
    {
        $labelUpper = strtoupper(trim($label));
        if (preg_match('/CC\s*([1-3])/', $labelUpper, $matches)) {
            return "CONTROLE CONTINU " . $matches[1];
        }
        if (preg_match('/DS\s*([1-5])/', $labelUpper, $matches)) {
            return "DEVOIR SURVEILLE " . $matches[1];
        }
        if (preg_match('/SEQ(?:UENCE)?\s*([1-6])/', $labelUpper, $matches)) {
            return "SEQUENCE " . $matches[1];
        }
        return $labelUpper;
    }

    // ── CONSTRUCTION DES DONNÉES DU BULLETIN ────────────────────────────────
    public function buildBulletinData(
        StudentEnrollment $enrollment,
        string $type,
        ?int $sequenceId,
        ?int $trimesterId,
        bool $forPdf = false,
        bool $inlineImages = false
    ): array {
        $enrollment->loadMissing([
            'student',
            'classGroup.level.section',
            'classGroup.academicYear',
            'classGroup.titularStaff',
            'academicYear',
        ]);

        $classGroup = $enrollment->classGroup;
        $commonData = $this->commonDocumentData();
        $school = $commonData['school'];
        $phones = $commonData['phones'];
        $agreements = $commonData['agreements'];
        $principalName = $commonData['principalName'];
        $inlineSchoolImages = $inlineImages ? $this->inlineSchoolImages($school) : null;

        if ($type === 'sequentiel') {
            $sequence  = $this->sequenceForBulletin($sequenceId);
            $details   = $this->buildSequenceSubjectDetails($classGroup, $enrollment, $sequence);
            $average   = $this->calc->sequenceAverage($enrollment, $sequence);
            $rankInfo  = $this->calc->classRank($classGroup, $enrollment, $sequence);
            $absences  = $this->calc->absenceTotals($enrollment, $sequence);
            $periodLabel = $sequence->label;
            
            $seqOfficialTitle = $this->getSequenceOfficialTitle($sequence->label);
            if (str_starts_with($seqOfficialTitle, 'SEQUENCE')) {
                $documentTitle = 'BULLETIN DE NOTES DE LA ' . $seqOfficialTitle;
            } else {
                $documentTitle = 'BULLETIN DE NOTES DU ' . $seqOfficialTitle;
            }

            $seqOfficialTitleEn = $this->getSequenceOfficialTitleEn($sequence->label);
            $documentTitleEn = $seqOfficialTitleEn . ' REPORT CARD';

            $periodHeaders = [];
            $periodAverages = [$average];
            $previousAverages = [];
            $council     = null;
            $distinction = $this->getDistinction($average);

        } elseif ($type === 'trimestriel') {
            $yearTrimesters = $this->calc->trimestersForAcademicYear((int) $classGroup->academic_year_id);
            $trimester = $yearTrimesters->firstWhere('id', $trimesterId);
            $sequences  = $trimester->sequences;

            $details = $this->buildTrimesterSubjectDetails(
                $classGroup, $enrollment, $sequences
            );
            $average  = $this->calc->trimesterAverage($enrollment, $trimester);
            $rankInfo = $this->trimesterRank($classGroup, $enrollment, $trimester);
            $absences = $this->absenceTotalsForPeriod($enrollment,
                $sequences->first()?->start_date, $sequences->last()?->end_date);
            $periodLabel = $trimester->label;
            $documentTitle = 'BULLETIN DE NOTES DU TRIMESTRE ' . $trimester->number;
            $documentTitleEn = 'REPORT CARD OF TRIMESTER ' . $trimester->number;
            $periodHeaders = $sequences->pluck('label')->toArray();

            $periodAverages = [];
            foreach ($sequences as $seq) {
                $periodAverages[] = $this->calc->sequenceAverage($enrollment, $seq);
            }

            $previousAverages = [];
            if ($trimester->number >= 2) {
                $tri1 = $yearTrimesters->firstWhere('number', 1);
                if ($tri1) {
                    $previousAverages['TRIM 1'] = $this->calc->trimesterAverage($enrollment, $tri1);
                }
            }
            if ($trimester->number >= 3) {
                $tri2 = $yearTrimesters->firstWhere('number', 2);
                if ($tri2) {
                    $previousAverages['TRIM 2'] = $this->calc->trimesterAverage($enrollment, $tri2);
                }
            }

            $council = $this->councilDecisionForLevel($classGroup->level);
            $distinction = $this->getDistinction($average);

        } else { // annuel
            $trimesters = $this->calc->trimestersForAcademicYear((int) $classGroup->academic_year_id);

            $details = $this->buildYearSubjectDetails($classGroup, $enrollment, $trimesters);
            $average  = $this->calc->yearAverage($enrollment);
            $rankInfo = $this->yearRank($classGroup, $enrollment);
            $absences = $this->absenceTotalsForPeriod($enrollment, null, null);
            $periodLabel = 'Année ' . $classGroup->academicYear->label;
            $documentTitle = 'BULLETIN DE NOTES ANNUEL';
            $documentTitleEn = 'ANNUAL REPORT CARD';
            $periodHeaders = $trimesters->map(fn($t) => 'TRIM ' . $t->number)->toArray();

            $periodAverages = [];
            foreach ($trimesters as $tri) {
                $periodAverages[] = $this->calc->trimesterAverage($enrollment, $tri);
            }

            $previousAverages = [];
            foreach ($trimesters as $tri) {
                $previousAverages['TRIM ' . $tri->number] = $this->calc->trimesterAverage($enrollment, $tri);
            }

            $council = $this->councilDecisionForLevel($classGroup->level);
            $distinction = $this->getDistinction($average);
        }

        $classSize = $this->classSize($classGroup);

        return [
            'enrollment'   => $enrollment,
            'classGroup'   => $classGroup,
            'school'       => $school,
            'phones'       => $phones,
            'agreements'   => $agreements,
            'principalName'=> $principalName,
            'type'         => $type,
            'periodLabel'  => $periodLabel,
            'periodHeaders'=> $periodHeaders,
            'details'      => $details,
            'average'      => $average,
            'rankInfo'     => $rankInfo,
            'absences'     => $absences,
            'council'      => $council,
            'distinction'  => $distinction,
            'appreciation' => $average !== null
                ? \App\Models\AppreciationScale::forGrade($average) : null,
            'studentPhoto'  => $this->studentPhotoPath($enrollment->student, $forPdf, $inlineImages),
            'inlineImages' => $inlineImages,
            'inlineSchoolLogo' => $inlineSchoolImages['logo'] ?? null,
            'inlineSchoolSeal' => $inlineSchoolImages['seal'] ?? null,
            'honorRollMinimum' => self::HONOR_ROLL_MINIMUM,
            'encouragementMinimum' => self::ENCOURAGEMENT_MINIMUM,
            'congratulationsMinimum' => self::CONGRATULATIONS_MINIMUM,
            'parentContacts'=> $this->buildParentContactLines($enrollment->student),
            'documentTitle' => $documentTitle,
            'documentTitleEn' => $documentTitleEn,
            'classSize'     => $classSize,
            'isRepeating'   => $enrollment->is_repeating ?? false,
            'academicYear'  => $classGroup->academicYear ?? $enrollment->academicYear,
            'previousAverages' => $previousAverages,
            'periodAverages' => $periodAverages,
        ];
    }

    private function buildSequenceSubjectDetails($classGroup, $enrollment, Sequence $sequence)
    {
        return $this->calc->buildSubjectDetails($classGroup, $enrollment, $sequence)
            ->map(fn ($detail) => array_merge($detail, [
                'total' => isset($detail['grade']) && $detail['grade'] !== null && !$detail['is_absent']
                    ? round($detail['grade'] * $detail['coefficient'], 2)
                    : null,
            ]));
    }

    private function buildTrimesterSubjectDetails($classGroup, $enrollment, $sequences)
    {
        $classSubjects = $this->calc->classSubjectsForGroup($classGroup);
        $allEnrollments = $this->calc->enrollmentsForClassGroup($classGroup);
        $gradesBySequence = $sequences->mapWithKeys(fn ($sequence) => [
            $sequence->id => $this->calc->sequenceGrades($enrollment, $sequence),
        ]);

        $teacherMap = $classSubjects->mapWithKeys(fn($cs) => [
            $cs->id => $this->formatTeacherName($cs->teacherAssignments->first()?->staff),
        ])->toArray();

        return $classSubjects->map(function ($cs) use ($classGroup, $enrollment, $sequences, $teacherMap, $allEnrollments, $gradesBySequence) {
            $sequenceIds = $sequences->pluck('id')->implode(',');
            $stats = $this->classSubjectStatistics(
                'trimester:' . $classGroup->id . ':' . $classGroup->academic_year_id . ':' . $cs->id . ':' . $sequenceIds,
                $allEnrollments,
                fn (StudentEnrollment $item) => $this->calc->calculateTrimesterSubjectGrade(
                    (int) $item->id,
                    (int) $cs->id,
                    $sequences
                )
            );
            $avg = $stats['grades_by_enrollment'][$enrollment->id] ?? null;
            $seqGrades = $sequences->map(fn ($sequence) => $gradesBySequence[$sequence->id][$cs->id] ?? null);

            return [
                'subject'      => $cs->subject,
                'coefficient'  => $cs->coefficient,
                'teacher'      => $teacherMap[$cs->id] ?? null,
                'grading_scale'=> (float) ($cs->grading_scale ?: 20),
                'seq_grades'   => $seqGrades->map(fn($g) => $g && !$g->is_absent ? $g->grade : ($g && $g->is_absent ? 'ABS' : null))->values()->toArray(),
                'seq_raw_grades' => $seqGrades->map(fn($g) => $g && !$g->is_absent
                    ? ($g->raw_grade ?? (($cs->grading_scale ?: 20) == 20 ? $g->grade : null))
                    : ($g && $g->is_absent ? 'ABS' : null))->values()->toArray(),
                'grade'        => $avg,
                'raw_grade'    => $avg !== null ? round($avg * (float) ($cs->grading_scale ?: 20) / 20, 2) : null,
                'total'        => $avg !== null ? round($avg * $cs->coefficient, 2) : null,
                'is_absent'    => false,
                'rank'         => $stats['rank_by_enrollment'][$enrollment->id] ?? null,
                'class_size'   => $stats['class_size'],
                'min'          => $stats['min'],
                'max'          => $stats['max'],
                'success_rate' => $stats['success_rate'],
                'appreciation' => $avg !== null
                    ? \App\Models\AppreciationScale::forGrade($avg) : null,
            ];
        });
    }

    private function classSubjectStatistics(string $key, Collection $enrollments, callable $averageForEnrollment): array
    {
        if (array_key_exists($key, $this->classSubjectStatisticsCache)) {
            return $this->classSubjectStatisticsCache[$key];
        }

        $gradesByEnrollment = $enrollments->mapWithKeys(fn (StudentEnrollment $item) => [
            $item->id => $averageForEnrollment($item),
        ]);
        $classGrades = $gradesByEnrollment->filter(fn ($grade) => $grade !== null)->values();
        $sortedGrades = $classGrades->sortDesc()->values();
        $rankByGrade = [];

        foreach ($sortedGrades as $index => $grade) {
            $gradeKey = (string) $grade;
            if (! array_key_exists($gradeKey, $rankByGrade)) {
                $rankByGrade[$gradeKey] = $index + 1;
            }
        }

        $rankByEnrollment = $gradesByEnrollment->mapWithKeys(fn ($grade, $enrollmentId) => [
            $enrollmentId => $grade === null ? null : ($rankByGrade[(string) $grade] ?? null),
        ])->all();
        $successCount = $classGrades->filter(fn ($grade) => $grade >= 10)->count();

        return $this->classSubjectStatisticsCache[$key] = [
            'grades_by_enrollment' => $gradesByEnrollment->all(),
            'rank_by_enrollment' => $rankByEnrollment,
            'class_size' => $classGrades->count(),
            'min' => $classGrades->min(),
            'max' => $classGrades->max(),
            'success_rate' => $classGrades->count() > 0
                ? round(($successCount / $classGrades->count()) * 100, 2)
                : 0,
        ];
    }

    private function buildYearSubjectDetails($classGroup, $enrollment, $trimesters)
    {
        $classSubjects = $this->calc->classSubjectsForGroup($classGroup);
        $allEnrollments = $this->calc->enrollmentsForClassGroup($classGroup);
        $sequencesByTrimester = $trimesters->mapWithKeys(fn ($trimester) => [
            $trimester->id => $trimester->sequences,
        ]);
        $periodKey = $trimesters->map(fn ($trimester) =>
            $trimester->id . ':' . $trimester->sequences->pluck('id')->implode(',')
        )->implode('|');

        $teacherMap = $classSubjects->mapWithKeys(fn($cs) => [
            $cs->id => $this->formatTeacherName($cs->teacherAssignments->first()?->staff),
        ])->toArray();

        return $classSubjects->map(function ($cs) use ($classGroup, $enrollment, $trimesters, $sequencesByTrimester, $periodKey, $teacherMap, $allEnrollments) {
            $trimesterAverages = $trimesters->map(fn ($trimester) =>
                $this->calc->calculateTrimesterSubjectGrade(
                    (int) $enrollment->id,
                    (int) $cs->id,
                    $sequencesByTrimester[$trimester->id]
                )
            );

            $validTrimesterAverages = $trimesterAverages->filter(fn($v) => $v !== null);
            $avg = $validTrimesterAverages->count() > 0
                ? round($validTrimesterAverages->avg(), 2)
                : null;

            $stats = $this->classSubjectStatistics(
                'year:' . $classGroup->id . ':' . $classGroup->academic_year_id . ':' . $cs->id . ':' . $periodKey,
                $allEnrollments,
                function (StudentEnrollment $item) use ($cs, $trimesters, $sequencesByTrimester) {
                $triAvgs = [];
                foreach ($trimesters as $trimester) {
                    $triAvg = $this->calc->calculateTrimesterSubjectGrade(
                        (int) $item->id,
                        (int) $cs->id,
                        $sequencesByTrimester[$trimester->id]
                    );
                    if ($triAvg !== null) {
                        $triAvgs[] = $triAvg;
                    }
                }
                return count($triAvgs) > 0
                    ? round(array_sum($triAvgs) / count($triAvgs), 2)
                    : null;
                }
            );

            return [
                'subject'             => $cs->subject,
                'coefficient'         => $cs->coefficient,
                'teacher'             => $teacherMap[$cs->id] ?? null,
                'grading_scale'       => (float) ($cs->grading_scale ?: 20),
                'trimester_averages'  => $trimesterAverages->values()->toArray(),
                'trimester_raw_averages' => $trimesterAverages->map(fn($value) =>
                    $value !== null ? round($value * (float) ($cs->grading_scale ?: 20) / 20, 2) : null
                )->values()->toArray(),
                'grade'               => $avg,
                'raw_grade'           => $avg !== null ? round($avg * (float) ($cs->grading_scale ?: 20) / 20, 2) : null,
                'total'               => $avg !== null ? round($avg * $cs->coefficient, 2) : null,
                'is_absent'           => false,
                'rank'                => $stats['rank_by_enrollment'][$enrollment->id] ?? null,
                'class_size'          => $stats['class_size'],
                'min'                 => $stats['min'],
                'max'                 => $stats['max'],
                'success_rate'        => $stats['success_rate'],
                'appreciation'        => $avg !== null
                    ? \App\Models\AppreciationScale::forGrade($avg) : null,
            ];
        });
    }

    private function studentPhotoPath($student, bool $forPdf = false, bool $inlineImages = false): ?string
    {
        if ($student->photo) {
            $relativePath = ltrim($student->photo, '/');
            $publicDisk = Storage::disk('public');
            if (! $publicDisk->exists($relativePath)) {
                return null;
            }

            if ($inlineImages) {
                return InlineImage::fromPublicDisk($relativePath);
            }

            $storagePath = $publicDisk->path($relativePath);
            if ($forPdf) {
                return 'file://' . str_replace('\\', '/', $storagePath);
            }

            return asset('storage/' . ltrim($student->photo, '/'));
        }

        return null;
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

    private function getDistinction(?float $average): ?Distinction
    {
        if ($average === null) return null;

        if ($average >= 16) return Distinction::positive()->first();
        return null;
    }

    public function sortEnrollmentsByMerit($enrollments, $classGroup, string $type, ?int $sequenceId, ?int $trimesterId)
    {
        $this->calc->enrollmentsForClassGroup($classGroup);

        return $this->averageRowsByMerit($enrollments, $classGroup, $type, $sequenceId, $trimesterId)
            ->pluck('enrollment')
            ->values();
    }

    private function averageRowsByMerit(
        $enrollments,
        ClassGroup $classGroup,
        string $type,
        ?int $sequenceId,
        ?int $trimesterId
    ) {
        [$sequence, $trimester] = $this->honorRollPeriodModels(
            $classGroup,
            $type,
            $sequenceId,
            $trimesterId
        );

        return collect($enrollments)
            ->map(fn (StudentEnrollment $enrollment) => [
                'enrollment' => $enrollment,
                'average' => match ($type) {
                    'sequentiel' => $sequence ? $this->calc->sequenceAverage($enrollment, $sequence) : null,
                    'trimestriel' => $trimester ? $this->calc->trimesterAverage($enrollment, $trimester) : null,
                    'annuel' => $this->calc->yearAverage($enrollment),
                    default => null,
                },
            ])
            ->sort(function (array $left, array $right) {
                $leftAverage = $left['average'];
                $rightAverage = $right['average'];

                if ($leftAverage !== null && $rightAverage === null) return -1;
                if ($leftAverage === null && $rightAverage !== null) return 1;
                if ($leftAverage !== null && $rightAverage !== null && abs($leftAverage - $rightAverage) > 0.001) {
                    return $leftAverage > $rightAverage ? -1 : 1;
                }

                $leftEnrollment = $left['enrollment'];
                $rightEnrollment = $right['enrollment'];
                $leftName = mb_strtoupper(trim(($leftEnrollment->student->last_name ?? '') . ' ' . ($leftEnrollment->student->first_name ?? '')), 'UTF-8');
                $rightName = mb_strtoupper(trim(($rightEnrollment->student->last_name ?? '') . ' ' . ($rightEnrollment->student->first_name ?? '')), 'UTF-8');

                return strcoll($leftName, $rightName);
            })
            ->values();
    }

    private function honorRollPeriodModels(
        ClassGroup $classGroup,
        string $type,
        ?int $sequenceId,
        ?int $trimesterId
    ): array {
        if ($type === 'sequentiel' && $sequenceId) {
            $sequence = Sequence::with('trimester.sequences')
                ->where('academic_year_id', $classGroup->academic_year_id)
                ->find($sequenceId);

            return [$sequence, null];
        }

        if ($type === 'trimestriel' && $trimesterId) {
            $trimester = Trimester::with('sequences')
                ->where('academic_year_id', $classGroup->academic_year_id)
                ->find($trimesterId);

            return [null, $trimester];
        }

        return [null, null];
    }

    private function honorRollPeriodLabel(
        ClassGroup $classGroup,
        string $type,
        ?int $sequenceId,
        ?int $trimesterId
    ): string {
        [$sequence, $trimester] = $this->honorRollPeriodModels(
            $classGroup,
            $type,
            $sequenceId,
            $trimesterId
        );

        if ($type === 'sequentiel') {
            abort_unless($sequence, 422, 'Séquence invalide pour cette année scolaire.');

            return $sequence->label;
        }

        if ($type === 'trimestriel') {
            abort_unless($trimester, 422, 'Trimestre invalide pour cette année scolaire.');

            return $trimester->label;
        }

        return 'Année scolaire';
    }

    private function honorRollCertificateData(
        StudentEnrollment $enrollment,
        float $average,
        int $rank,
        string $type,
        string $periodLabel,
        \App\Models\SchoolSetting $school,
        string $principalName
    ): array {
        $enrollment->loadMissing([
        'student',
        'classGroup.level.section',
        'classGroup.academicYear',
        ]);

        return [
        'enrollment' => $enrollment,
        'classGroup' => $enrollment->classGroup,
        'school' => $school,
        'academicYear' => $enrollment->classGroup->academicYear ?? $enrollment->academicYear,
        'principalName' => $principalName,
        'type' => $type,
        'periodLabel' => $periodLabel,
        'average' => $average,
        'rankInfo' => ['rank' => $rank],
        'appreciation' => \App\Models\AppreciationScale::forGrade($average),
        'studentPhoto' => $this->studentPhotoPath($enrollment->student, false, true),
        'encouragementMinimum' => self::ENCOURAGEMENT_MINIMUM,
        'congratulationsMinimum' => self::CONGRATULATIONS_MINIMUM,
        ];
    }

    private function commonDocumentData(): array
    {
        return $this->commonDocumentData ??= [
            'school' => \App\Models\SchoolSetting::instance(),
            'phones' => \App\Models\SchoolPhone::orderByDesc('is_primary')->get(),
            'agreements' => \App\Models\SchoolAgreement::orderBy('cycle')->get(),
            'principalName' => $this->principalName(),
        ];
    }

    private function inlineSchoolImages($school): array
    {
        return $this->inlineSchoolImagesCache ??= [
            'logo' => $school->logo
                ? (InlineImage::fromPublicDisk($school->logo) ?? $this->fallbackInlineLogo())
                : $this->fallbackInlineLogo(),
            'seal' => $school->signature_seal
                ? InlineImage::fromPublicDisk($school->signature_seal)
                : null,
        ];
    }

    private function fallbackInlineLogo(): ?string
    {
        $fallbackPath = public_path('images/logo.jpg');

        return file_exists($fallbackPath)
            ? InlineImage::fromAbsolutePath($fallbackPath)
            : null;
    }

    private function sequenceForBulletin(?int $sequenceId): ?Sequence
    {
        if ($sequenceId === null) {
            return null;
        }

        if (! array_key_exists($sequenceId, $this->sequencesById)) {
            $this->sequencesById[$sequenceId] = Sequence::with('trimester')->find($sequenceId);
        }

        return $this->sequencesById[$sequenceId];
    }

    private function councilDecisionForLevel($level): ?CouncilDecision
    {
        $levelId = (int) $level->id;

        if (! array_key_exists($levelId, $this->councilDecisionsByLevel)) {
            $this->councilDecisionsByLevel[$levelId] = CouncilDecision::active()
                ->forLevel($level)
                ->first();
        }

        return $this->councilDecisionsByLevel[$levelId];
    }

    private function classSize(ClassGroup $classGroup): int
    {
        $key = $classGroup->id . ':' . $classGroup->academic_year_id;

        return $this->classSizes[$key] ??= StudentEnrollment::where([
            'class_group_id' => $classGroup->id,
            'academic_year_id' => $classGroup->academic_year_id,
            'status' => StudentEnrollment::STATUS_ACTIVE,
        ])->count();
    }

    private function principalName(): string
    {
        $principalName = \App\Models\Staff::whereHas('positions', function ($query) {
        $query->where('position', 'directeur');
        })->first()?->full_name;

        if (! $principalName) {
        $principalName = \App\Models\Staff::whereHas('positions', function ($query) {
            $query->where('position', 'prefet_des_etudes');
        })->first()?->full_name ?? '—';
        }

        return $principalName;
    }

    private function trimesterRank($classGroup, $enrollment, $trimester): array
    {
        $summary = $this->calc->trimesterRank($classGroup, $enrollment, $trimester);

        return [
            'rank' => $summary['rank'],
            'class_size' => $summary['class_size'],
            'class_average' => $summary['class_average']
                ? round($summary['class_average'], 2)
                : null,
            'highest' => $summary['highest'],
            'lowest' => $summary['lowest'],
            'averages_count' => $summary['averages_count'],
            'success_rate' => $summary['success_rate'],
        ];
    }

    private function yearRank($classGroup, $enrollment): array
    {
        $summary = $this->calc->yearRank($classGroup, $enrollment);

        return [
            'rank' => $summary['rank'],
            'class_size' => $summary['class_size'],
            'class_average' => $summary['class_average']
                ? round($summary['class_average'], 2)
                : null,
            'highest' => $summary['highest'],
            'lowest' => $summary['lowest'],
            'averages_count' => $summary['averages_count'],
            'success_rate' => $summary['success_rate'],
        ];
    }

    private function getSequenceOfficialTitleEn(string $label): string
    {
        $labelUpper = strtoupper(trim($label));
        if (preg_match('/CC\s*([1-3])/', $labelUpper, $matches)) {
            return "CONTINUOUS ASSESSMENT " . $matches[1];
        }
        if (preg_match('/DS\s*([1-5])/', $labelUpper, $matches)) {
            return "SUPERVISED TEST " . $matches[1];
        }
        if (preg_match('/SEQ(?:UENCE)?\s*([1-6])/', $labelUpper, $matches)) {
            return "SEQUENCE " . $matches[1];
        }
        return $labelUpper;
    }

    private function formatTeacherName(?Staff $staff): ?string
    {
        if (!$staff) {
            return null;
        }

        $genderPrefix = '';
        if ($staff->gender) {
            $gender = strtoupper(trim($staff->gender));
            if ($gender === 'F' || $gender === 'FEMALE' || $gender === 'FEMME') {
                $genderPrefix = 'Mme ';
            } else {
                $genderPrefix = 'M. ';
            }
        }

        $lastNameWords = preg_split('/\s+/u', trim((string) $staff->last_name), -1, PREG_SPLIT_NO_EMPTY);
        $firstNameWords = preg_split('/\s+/u', trim((string) $staff->first_name), -1, PREG_SPLIT_NO_EMPTY);
        $lastName = isset($lastNameWords[0]) ? mb_strtoupper($lastNameWords[0], 'UTF-8') : '';
        $firstName = isset($firstNameWords[0])
            ? mb_convert_case($firstNameWords[0], MB_CASE_TITLE, 'UTF-8')
            : '';
        $fullName = trim($lastName . ' ' . $firstName);

        return trim($genderPrefix . $fullName);
    }

    private function absenceTotalsForPeriod($enrollment, $start, $end): array
    {
        $query = \App\Models\Absence::where('student_enrollment_id', $enrollment->id);
        if ($start && $end) $query->whereBetween('absence_date', [$start, $end]);
        $absences = $query->get();

        return [
            'justified'   => (float)$absences->where('is_justified', true)->sum('hours'),
            'unjustified' => (float)$absences->where('is_justified', false)->sum('hours'),
            'total'       => (float)$absences->sum('hours'),
        ];
    }

    // ── API : Élèves d'une classe (utilisée par la page de génération) ───────
    public function apiStudents(Request $request)
    {
        $classId    = (int)$request->input('class_id');
        $activeYear = AcademicYear::active();
        $type = (string) $request->input('type', 'sequentiel');

        if (! $classId || ! $activeYear) {
            return response()->json(['students' => []]);
        }

        if (! in_array($type, ['sequentiel', 'trimestriel', 'annuel'], true)) {
            return response()->json(['message' => 'Type de période invalide.'], 422);
        }

        $classGroup = ClassGroup::with(['level.section', 'academicYear'])
            ->where('academic_year_id', $activeYear->id)
            ->find($classId);
        if (! $classGroup) {
            return response()->json(['students' => []]);
        }

        $enrollments = StudentEnrollment::where([
            'class_group_id'   => $classId,
            'academic_year_id' => $activeYear->id,
            'status'           => 'active',
        ])->with(['student', 'classGroup.level.section'])
        ->get();
        $rows = $this->averageRowsByMerit(
            $enrollments,
            $classGroup,
            $type,
            $request->integer('sequence_id') ?: null,
            $request->integer('trimester_id') ?: null
        );
        $eligibleEnrollmentIds = $rows
            ->filter(fn (array $row) => $row['average'] !== null && $row['average'] >= self::HONOR_ROLL_MINIMUM)
            ->mapWithKeys(fn (array $row) => [(int) $row['enrollment']->id => true]);
        $students = $enrollments
            ->sortBy('student.last_name')
            ->map(fn ($enrollment) => [
                'id' => $enrollment->id,
                'full_name' => $enrollment->student->full_name,
                'matricule' => $enrollment->student->matricule,
                'gender' => $enrollment->student->gender,
                'honor_roll_eligible' => $eligibleEnrollmentIds->has((int) $enrollment->id),
            ])->values();

        return response()->json([
            'students' => $students,
            'honor_roll_count' => $eligibleEnrollmentIds->count(),
        ]);
    }
}
