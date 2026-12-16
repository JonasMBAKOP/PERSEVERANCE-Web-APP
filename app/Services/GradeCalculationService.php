<?php

namespace App\Services;

use App\Models\Absence;
use App\Models\AppreciationScale;
use App\Models\ClassGroup;
use App\Models\Grade;
use App\Models\Sequence;
use App\Models\StudentEnrollment;
use App\Models\Trimester;
use Illuminate\Support\Collection;

class GradeCalculationService
{
    private array $gradesByEnrollment = [];

    private array $classGradesBySubjectSequence = [];

    private array $sequenceAverages = [];

    private array $trimesterSubjectAverages = [];

    private array $trimesterAverages = [];

    private array $yearAverages = [];

    private array $classSubjectsByGroup = [];

    private array $classEnrollmentsByGroup = [];

    private array $enrollmentsById = [];

    private array $trimestersByYear = [];

    private array $sequenceRankSummaries = [];

    private array $trimesterRankSummaries = [];

    private array $yearRankSummaries = [];

    private function activeClassSubjects(ClassGroup $classGroup): Collection
    {
        return $this->classSubjectsByGroup[$classGroup->id] ??= $classGroup->classSubjects()
            ->where('is_active', true)
            ->with(['subject.category', 'teacherAssignments.staff'])
            ->get();
    }

    private function classEnrollments(ClassGroup $classGroup): Collection
    {
        $key = $classGroup->id . ':' . $classGroup->academic_year_id;

        if (! array_key_exists($key, $this->classEnrollmentsByGroup)) {
            $enrollments = StudentEnrollment::where([
                'class_group_id' => $classGroup->id,
                'academic_year_id' => $classGroup->academic_year_id,
                'status' => StudentEnrollment::STATUS_ACTIVE,
            ])->with([
                'classGroup.level.section',
                'grades.classSubject.subject',
            ])->get();

            foreach ($enrollments as $enrollment) {
                $this->enrollmentsById[$enrollment->id] = $enrollment;
            }

            $this->classEnrollmentsByGroup[$key] = $enrollments;
        }

        return $this->classEnrollmentsByGroup[$key];
    }

    private function trimestersForYear(int $academicYearId): Collection
    {
        return $this->trimestersByYear[$academicYearId] ??= Trimester::where('academic_year_id', $academicYearId)
            ->with(['sequences' => fn ($query) => $query->orderBy('number')])
            ->orderBy('number')
            ->get();
    }

    public function classSubjectsForGroup(ClassGroup $classGroup): Collection
    {
        return $this->activeClassSubjects($classGroup);
    }

    public function enrollmentsForClassGroup(ClassGroup $classGroup): Collection
    {
        return $this->classEnrollments($classGroup);
    }

    public function trimestersForAcademicYear(int $academicYearId): Collection
    {
        return $this->trimestersForYear($academicYearId);
    }

    private function gradesForEnrollment(int $enrollmentId, ?StudentEnrollment $enrollment = null): Collection
    {
        if (! array_key_exists($enrollmentId, $this->gradesByEnrollment)) {
            $enrollment = $this->enrollmentsById[$enrollmentId] ?? $enrollment;
            if ($enrollment && $enrollment->relationLoaded('grades')) {
                $enrollment->loadMissing('grades.classSubject.subject');
                $grades = $enrollment->grades;
            } else {
                $grades = Grade::where('student_enrollment_id', $enrollmentId)
                    ->with('classSubject.subject')
                    ->get();
            }

            $this->gradesByEnrollment[$enrollmentId] = $grades
                ->keyBy(fn (Grade $grade) => $grade->class_subject_id . ':' . $grade->sequence_id);
        }

        return $this->gradesByEnrollment[$enrollmentId];
    }

    private function gradeForEnrollment(int $enrollmentId, int $classSubjectId, int $sequenceId): ?Grade
    {
        return $this->gradesForEnrollment($enrollmentId)[$classSubjectId . ':' . $sequenceId] ?? null;
    }

    private function classGradesForSubjectSequence(
        int $classSubjectId,
        int $sequenceId,
        Collection $enrollmentIds
    ): Collection {
        $key = $classSubjectId . ':' . $sequenceId . ':' . $enrollmentIds->implode(',');

        return $this->classGradesBySubjectSequence[$key] ??= Grade::where('class_subject_id', $classSubjectId)
            ->where('sequence_id', $sequenceId)
            ->whereIn('student_enrollment_id', $enrollmentIds)
            ->whereNotNull('grade')
            ->orderByDesc('grade')
            ->get();
    }

    /**
     * Calcule les moyennes par matière pour un élève sur une séquence donnée.
     * Retourne une collection [class_subject_id => ['grade'=>, 'coef'=>, 'subject'=>]]
     */
    public function sequenceGrades(StudentEnrollment $enrollment, Sequence $sequence): Collection
    {
        return $this->gradesForEnrollment((int) $enrollment->id, $enrollment)
            ->filter(fn (Grade $grade) => (int) $grade->sequence_id === (int) $sequence->id)
            ->keyBy('class_subject_id');
    }

    public function gradesForStudentEnrollment(StudentEnrollment $enrollment): Collection
    {
        return $this->gradesForEnrollment((int) $enrollment->id, $enrollment);
    }

    /**
     * Moyenne générale séquentielle d'un élève = somme(note×coef)/somme(coef)
     */
    public function sequenceAverage(StudentEnrollment $enrollment, Sequence $sequence): ?float
    {
        $key = $enrollment->id . ':' . $sequence->id;
        if (array_key_exists($key, $this->sequenceAverages)) {
            return $this->sequenceAverages[$key];
        }

        $grades = $this->sequenceGrades($enrollment, $sequence);
        $totalPoints = 0;
        $totalCoef   = 0;

        foreach ($grades as $g) {
            if ($g->is_absent) {
                $totalCoef += $g->classSubject->coefficient;
                continue;
            }
            if ($g->grade === null) continue;

            $totalPoints += (float)$g->grade * $g->classSubject->coefficient;
            $totalCoef   += $g->classSubject->coefficient;
        }

        return $this->sequenceAverages[$key] = $totalCoef > 0
            ? round($totalPoints / $totalCoef, 2)
            : null;
    }

    /**
     * Calcule la note d'une matière pour un trimestre donné (CC = 20%, DS = 40%)
     */
    public function calculateTrimesterSubjectGrade(int $enrollmentId, int $classSubjectId, Collection $sequences): ?float
    {
        $sequenceIds = $sequences->pluck('id')->implode(',');
        $key = $enrollmentId . ':' . $classSubjectId . ':' . $sequenceIds;
        if (array_key_exists($key, $this->trimesterSubjectAverages)) {
            return $this->trimesterSubjectAverages[$key];
        }

        $grades = $sequences->map(fn ($sequence) =>
            $this->gradeForEnrollment($enrollmentId, $classSubjectId, (int) $sequence->id)
        );

        $validGrades = $grades->filter(
            fn($g) => $g && $g->grade !== null && !$g->is_absent
        )->values();

        if ($validGrades->isEmpty()) {
            return $this->trimesterSubjectAverages[$key] = null;
        }

        // Every trimester contains exactly two sequences. Their available grades have equal weight.
        $vals = $validGrades->pluck('grade')->map(fn($g) => (float)$g);
        return $this->trimesterSubjectAverages[$key] = round($vals->avg(), 2);
    }

    /**
     * Moyenne trimestrielle générale d'un élève = sum(Moyenne_Matiere × Coef) / sum(Coef)
     */
    public function trimesterAverage(StudentEnrollment $enrollment, Trimester $trimester): ?float
    {
        $key = $enrollment->id . ':' . $trimester->id;
        if (array_key_exists($key, $this->trimesterAverages)) {
            return $this->trimesterAverages[$key];
        }

        $classGroup = $enrollment->classGroup;
        $sequences = $trimester->sequences;
        $classSubjects = $this->activeClassSubjects($classGroup);

        $totalPoints = 0;
        $totalCoef   = 0;

        foreach ($classSubjects as $cs) {
            $avg = $this->calculateTrimesterSubjectGrade($enrollment->id, $cs->id, $sequences);
            if ($avg !== null) {
                $totalPoints += $avg * $cs->coefficient;
                $totalCoef   += $cs->coefficient;
            }
        }

        return $this->trimesterAverages[$key] = $totalCoef > 0
            ? round($totalPoints / $totalCoef, 2)
            : null;
    }

    /**
     * Moyenne annuelle = sum(Moyenne_Matiere_Annuelle × Coef) / sum(Coef)
     */
    public function yearAverage(StudentEnrollment $enrollment): ?float
    {
        $key = $enrollment->id . ':' . $enrollment->academic_year_id;
        if (array_key_exists($key, $this->yearAverages)) {
            return $this->yearAverages[$key];
        }

        $trimesters = $this->trimestersForYear((int) $enrollment->academic_year_id);
        $classGroup = $enrollment->classGroup;
        $classSubjects = $this->activeClassSubjects($classGroup);

        $totalPoints = 0;
        $totalCoef   = 0;

        foreach ($classSubjects as $cs) {
            $trimesterAverages = [];
            foreach ($trimesters as $tri) {
                $triAvg = $this->calculateTrimesterSubjectGrade($enrollment->id, $cs->id, $tri->sequences);
                if ($triAvg !== null) {
                    $trimesterAverages[] = $triAvg;
                }
            }
            if (count($trimesterAverages) > 0) {
                $subjectYearAvg = round(array_sum($trimesterAverages) / count($trimesterAverages), 2);
                $totalPoints += $subjectYearAvg * $cs->coefficient;
                $totalCoef   += $cs->coefficient;
            }
        }

        return $this->yearAverages[$key] = $totalCoef > 0
            ? round($totalPoints / $totalCoef, 2)
            : null;
    }

    /**
     * Calcule le détail complet par matière pour le bulletin
     * (note séquence, moyenne, coef, rang dans la matière, appréciation)
     */
    public function buildSubjectDetails(
        ClassGroup $classGroup,
        StudentEnrollment $enrollment,
        Sequence $sequence
    ): Collection {
        $classSubjects = $this->activeClassSubjects($classGroup)
            ->sortBy('subject_id')
            ->values();
        $allEnrollments = $this->classEnrollments($classGroup);
        $allEnrollmentIds = $allEnrollments->pluck('id');

        $details = collect();

        foreach ($classSubjects as $cs) {
            $grade = $this->gradeForEnrollment(
                (int) $enrollment->id,
                (int) $cs->id,
                (int) $sequence->id
            );

            // Rang dans la matière (parmi toute la classe)
            $classGrades = $this->classGradesForSubjectSequence(
                (int) $cs->id,
                (int) $sequence->id,
                $allEnrollmentIds
            );

            $rank = null;
            if ($grade && $grade->grade !== null) {
                $rank = $classGrades->search(
                    fn($g) => $g->student_enrollment_id === $enrollment->id
                );
                $rank = $rank !== false ? $rank + 1 : null;
            }

            $gradesValues = $classGrades->pluck('grade')->map(fn($g) => (float)$g);
            $max = $gradesValues->max();
            $min = $gradesValues->min();
            $successCount = $gradesValues->filter(fn($g) => $g >= 10)->count();
            $successRate = $gradesValues->count() > 0 ? round(($successCount / $gradesValues->count()) * 100, 2) : 0;

            $teacherModel = $cs->teacherAssignments->first()?->staff;
            $teacherFormatted = null;
            if ($teacherModel) {
                $gender = strtoupper(trim((string) $teacherModel->gender));
                $genderPrefix = in_array($gender, ['F', 'FEMALE', 'FEMME'], true) ? 'Mme ' : 'M. ';
                $lastNameWords = preg_split('/\s+/u', trim((string) $teacherModel->last_name), -1, PREG_SPLIT_NO_EMPTY);
                $firstNameWords = preg_split('/\s+/u', trim((string) $teacherModel->first_name), -1, PREG_SPLIT_NO_EMPTY);
                $lastName = isset($lastNameWords[0]) ? mb_strtoupper($lastNameWords[0], 'UTF-8') : '';
                $firstName = isset($firstNameWords[0])
                    ? mb_convert_case($firstNameWords[0], MB_CASE_TITLE, 'UTF-8')
                    : '';
                $teacherFormatted = trim($genderPrefix . $lastName . ' ' . $firstName);
            }

            $appreciation = $grade && $grade->grade !== null
                ? AppreciationScale::forGrade((float)$grade->grade)
                : null;

            $details->push([
                'subject'      => $cs->subject,
                'coefficient'  => $cs->coefficient,
                'teacher'      => $teacherFormatted,
                'grade'        => $grade?->grade,
                'raw_grade'    => $grade?->raw_grade ?? (($cs->grading_scale ?: 20) == 20 ? $grade?->grade : null),
                'grading_scale'=> (float) ($cs->grading_scale ?: 20),
                'is_absent'    => $grade?->is_absent ?? false,
                'rank'         => $rank,
                'class_size'   => $classGrades->count(),
                'min'          => $min,
                'max'          => $max,
                'success_rate' => $successRate,
                'appreciation' => $appreciation,
            ]);
        }

        return $details;
    }

    /**
     * Rang général de l'élève dans la classe pour une séquence
     */
    public function classRank(ClassGroup $classGroup, StudentEnrollment $enrollment, Sequence $sequence): array
    {
        $key = $classGroup->id . ':' . $classGroup->academic_year_id . ':' . $sequence->id;
        if (! array_key_exists($key, $this->sequenceRankSummaries)) {
            $enrollments = $this->classEnrollments($classGroup);
            $averages = $enrollments->map(fn ($item) => [
                'enrollment_id' => $item->id,
                'average' => $this->sequenceAverage($item, $sequence),
            ])->filter(fn ($row) => $row['average'] !== null)
                ->sortByDesc('average')
                ->values();
            $successCount = $averages->filter(fn ($row) => $row['average'] >= 10)->count();

            $this->sequenceRankSummaries[$key] = [
                'ranks' => $averages->mapWithKeys(
                    fn (array $row, int $index) => [$row['enrollment_id'] => $index + 1]
                )->all(),
                'summary' => [
                    'class_size' => $enrollments->count(),
                    'class_average' => $averages->avg('average') !== null
                        ? round($averages->avg('average'), 2)
                        : null,
                    'highest' => $averages->max('average'),
                    'lowest' => $averages->min('average'),
                    'averages_count' => $successCount,
                    'success_rate' => $averages->count() > 0
                        ? round(($successCount / $averages->count()) * 100, 2)
                        : 0,
                ],
            ];
        }

        return ['rank' => $this->sequenceRankSummaries[$key]['ranks'][$enrollment->id] ?? null]
            + $this->sequenceRankSummaries[$key]['summary'];
    }

    public function trimesterRank(ClassGroup $classGroup, StudentEnrollment $enrollment, Trimester $trimester): array
    {
        $key = $classGroup->id . ':' . $classGroup->academic_year_id . ':' . $trimester->id;
        if (! array_key_exists($key, $this->trimesterRankSummaries)) {
            $enrollments = $this->classEnrollments($classGroup);
            $averages = $enrollments->map(fn ($item) => [
                'enrollment_id' => $item->id,
                'average' => $this->trimesterAverage($item, $trimester),
            ])->filter(fn ($row) => $row['average'] !== null)
                ->sortByDesc('average')
                ->values();
            $successCount = $averages->filter(fn ($row) => $row['average'] >= 10)->count();
            $classAverage = $averages->avg('average') !== null
                ? round($averages->avg('average'), 2)
                : null;

            $this->trimesterRankSummaries[$key] = [
                'ranks' => $averages->mapWithKeys(
                    fn (array $row, int $index) => [$row['enrollment_id'] => $index + 1]
                )->all(),
                'summary' => [
                    'class_size' => $enrollments->count(),
                    'class_average' => $classAverage,
                    'highest' => $averages->max('average'),
                    'lowest' => $averages->min('average'),
                    'averages_count' => $successCount,
                    'success_rate' => $averages->count() > 0
                        ? round(($successCount / $averages->count()) * 100, 2)
                        : 0,
                    'average' => $classAverage,
                ],
            ];
        }

        return ['rank' => $this->trimesterRankSummaries[$key]['ranks'][$enrollment->id] ?? null]
            + $this->trimesterRankSummaries[$key]['summary'];
    }

    public function yearRank(ClassGroup $classGroup, StudentEnrollment $enrollment): array
    {
        $key = $classGroup->id . ':' . $classGroup->academic_year_id;
        if (! array_key_exists($key, $this->yearRankSummaries)) {
            $enrollments = $this->classEnrollments($classGroup);
            $averages = $enrollments->map(fn ($item) => [
                'enrollment_id' => $item->id,
                'average' => $this->yearAverage($item),
            ])->filter(fn ($row) => $row['average'] !== null)
                ->sortByDesc('average')
                ->values();
            $successCount = $averages->filter(fn ($row) => $row['average'] >= 10)->count();

            $this->yearRankSummaries[$key] = [
                'ranks' => $averages->mapWithKeys(
                    fn (array $row, int $index) => [$row['enrollment_id'] => $index + 1]
                )->all(),
                'summary' => [
                    'class_size' => $enrollments->count(),
                    'class_average' => $averages->avg('average') !== null
                        ? round($averages->avg('average'), 2)
                        : null,
                    'highest' => $averages->max('average'),
                    'lowest' => $averages->min('average'),
                    'averages_count' => $successCount,
                    'success_rate' => $averages->count() > 0
                        ? round(($successCount / $averages->count()) * 100, 2)
                        : 0,
                ],
            ];
        }

        return ['rank' => $this->yearRankSummaries[$key]['ranks'][$enrollment->id] ?? null]
            + $this->yearRankSummaries[$key]['summary'];
    }

    /**
     * Total des heures d'absence (justifiées/injustifiées) sur une période
     */
    public function absenceTotals(StudentEnrollment $enrollment, ?Sequence $sequence = null): array
    {
        $query = Absence::where('student_enrollment_id', $enrollment->id);

        if ($sequence) {
            $query->whereBetween('absence_date', [
                $sequence->start_date, $sequence->end_date,
            ]);
        }

        $absences = $query->get();

        return [
            'justified'   => (float)$absences->where('is_justified', true)->sum('hours'),
            'unjustified' => (float)$absences->where('is_justified', false)->sum('hours'),
            'total'       => (float)$absences->sum('hours'),
        ];
    }
}
