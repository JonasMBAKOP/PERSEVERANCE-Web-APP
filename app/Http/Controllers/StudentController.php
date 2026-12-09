<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreEnrollmentRequest;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\ClassSubject;
use App\Models\Grade;
use App\Models\InfirmaryVisit;
use App\Models\Section;
use App\Models\Student;
use App\Models\StudentEnrollment;
use App\Models\StudentPayment;
use App\Services\EnrollmentService;
use App\Services\StudentDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;

class StudentController extends Controller
{
    public function __construct(
        private readonly EnrollmentService $enrollments,
        private readonly StudentDocumentService $documents
    ) {}
    // ── LISTE ─────────────────────────────────────────────────────────────
    public function index(Request $request)
    {
        $activeYear = AcademicYear::active();
        /** @var User $user */
        $user = Auth::user();
        $isTeacher = $user?->isTeacherOnly() ?? false;
        $teacherClassIds = collect();

        if ($isTeacher && $activeYear && $user->staff) {
            $teacherClassIds = ClassSubject::whereHas('teacherAssignments', function ($query) use ($user, $activeYear) {
                $query->where('staff_id', $user->staff->id)
                    ->where('academic_year_id', $activeYear->id);
            })->pluck('class_group_id')->unique()->values();
        }

        $selectedYearId = $isTeacher ? $activeYear?->id : $request->input('year_id', $activeYear?->id);
        $selectedYear   = $selectedYearId
            ? AcademicYear::find($selectedYearId)
            : null;

        $query = Student::query();
        $renewalFilter = ! $isTeacher && $request->input('renewal') === 'pending';

        // Filtrer par classe / année
        if ($selectedYear) {
            if ($renewalFilter && $selectedYear->is_active) {
                $query->whereDoesntHave('enrollments', fn ($q) =>
                    $q->where('academic_year_id', $selectedYear->id)
                      ->where('status', StudentEnrollment::STATUS_ACTIVE)
                )->whereHas('enrollments', fn ($q) =>
                    $q->whereHas('academicYear', fn ($y) =>
                        $y->where('start_date', '<', $selectedYear->start_date)
                    )
                );
            } else {
                $query->whereHas('enrollments', fn ($q) =>
                    $q->where('academic_year_id', $selectedYear->id)
                );
            }
        }

        if ($isTeacher) {
            $query->whereHas('enrollments', function ($enrollments) use ($selectedYear, $teacherClassIds) {
                $enrollments->where('academic_year_id', $selectedYear?->id)
                    ->where('status', StudentEnrollment::STATUS_ACTIVE)
                    ->whereIn('class_group_id', $teacherClassIds);
            });
        }

        $years = $isTeacher
            ? collect([$activeYear])->filter()
            : AcademicYear::orderByDesc('start_date')->get();
        $classes = $selectedYear
            ? ClassGroup::where('academic_year_id', $selectedYear->id)
                ->when($isTeacher, fn ($query) => $query->whereIn('id', $teacherClassIds))
                ->with('level.section')->orderBy('name')->get()
            : collect();
        $sections = Section::whereIn('id', $classes->pluck('level.section_id')->filter()->unique())->orderBy('id')->get();
        $availableSectionIds = $sections->pluck('id')->values();
        $requestedSectionId = $request->filled('section_id') ? $request->integer('section_id') : null;
        $selectedSectionId = $isTeacher && $availableSectionIds->count() === 1
            ? $availableSectionIds->first()
            : ($availableSectionIds->contains($requestedSectionId) ? $requestedSectionId : null);
        if ($selectedSectionId) {
            $classes = $classes->filter(fn ($class) => (int) $class->level?->section_id === (int) $selectedSectionId)->values();
        }
        $availableClassIds = $classes->pluck('id')->values();
        $selectedClassId = $isTeacher && $availableClassIds->count() === 1
            ? $availableClassIds->first()
            : ($availableClassIds->contains($request->integer('class_id')) ? $request->integer('class_id') : null);

        // Filtrer par classe spécifique
        if ($selectedClassId) {
            $query->whereHas('enrollments', function ($q) use ($selectedClassId, $selectedYear, $renewalFilter) {
                $q->where('class_group_id', $selectedClassId);

                if ($renewalFilter && $selectedYear) {
                    $q->whereHas('academicYear', fn ($y) => $y->where('start_date', '<', $selectedYear->start_date));
                } elseif ($selectedYear) {
                    $q->where('academic_year_id', $selectedYear->id);
                }
            });
        }

        // Filtrer par section
        if ($selectedSectionId) {
            $query->whereHas('enrollments', function ($q) use ($selectedSectionId, $selectedYear, $renewalFilter) {
                $q->whereHas('classGroup.level', fn($levelQuery) =>
                    $levelQuery->where('section_id', $selectedSectionId)
                );

                if ($renewalFilter && $selectedYear) {
                    $q->whereHas('academicYear', fn ($y) => $y->where('start_date', '<', $selectedYear->start_date));
                } elseif ($selectedYear) {
                    $q->where('academic_year_id', $selectedYear->id);
                }
            });
        }

        // Recherche
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn($q) =>
                $q->where('first_name',  'like', "%{$s}%")
                  ->orWhere('last_name',  'like', "%{$s}%")
                  ->orWhere('matricule',  'like', "%{$s}%")
            );
        }

        $students = $query
            ->with([
                'enrollments' => function ($q) use ($selectedYear, $renewalFilter) {
                    $q->with('classGroup.level.section', 'academicYear');

                    if ($renewalFilter && $selectedYear) {
                        $q->whereHas('academicYear', fn ($y) =>
                            $y->where('start_date', '<', $selectedYear->start_date)
                        );
                    } elseif ($selectedYear) {
                        $q->where('academic_year_id', $selectedYear->id);
                    }
                },
            ])
            ->orderBy('last_name')->orderBy('first_name')
            ->paginate(50)->withQueryString();

        // Les indicateurs reprennent exactement le périmètre de la liste filtrée.
        $statsQuery = clone $query;
        $stats = [
            'total' => (clone $statsQuery)->count(),
            'boys' => (clone $statsQuery)->where('gender', 'M')->count(),
            'girls' => (clone $statsQuery)->where('gender', 'F')->count(),
            'repeating' => $selectedYear
                ? (clone $statsQuery)->whereHas('enrollments', function ($q) use ($selectedYear) {
                    $q->where('academic_year_id', $selectedYear->id)->where('is_repeating', true);
                })->count()
                : 0,
        ];

        // Année éditable = active uniquement
        $isYearEditable = $selectedYear && $selectedYear->is_active;
        $pendingRenewal = ! $isTeacher && $activeYear
            ? (clone $this->pendingRenewalQuery($activeYear, $selectedSectionId, $selectedClassId))->count()
            : 0;

        $listPrintParams = $this->documents->listPrintParamsFromIndexFilters(
            $selectedYear,
            $selectedClassId,
            $selectedSectionId,
            $renewalFilter
        );

        if ($isTeacher) {
            $listPrintParams = null;
        }

        return view('students.index', compact(
            'students', 'years', 'sections', 'classes',
            'selectedYear', 'stats', 'activeYear', 'isYearEditable',
            'renewalFilter', 'pendingRenewal', 'listPrintParams', 'isTeacher',
            'availableSectionIds', 'availableClassIds', 'selectedSectionId', 'selectedClassId'
        ));
    }

    private function pendingRenewalQuery(AcademicYear $activeYear, ?int $sectionId, ?int $classId)
    {
        return Student::query()
            ->whereDoesntHave('enrollments', fn ($q) => $q
                ->where('academic_year_id', $activeYear->id)
                ->where('status', StudentEnrollment::STATUS_ACTIVE))
            ->whereHas('enrollments', function ($q) use ($activeYear, $sectionId, $classId) {
                $q->whereHas('academicYear', fn ($year) => $year->where('start_date', '<', $activeYear->start_date))
                    ->when($classId, fn ($query) => $query->where('class_group_id', $classId))
                    ->when($sectionId, fn ($query) => $query->whereHas('classGroup.level', fn ($level) => $level->where('section_id', $sectionId)));
            });
    }

    // ── FORMULAIRE CRÉATION ───────────────────────────────────────────────
    public function create(Request $request)
    {
        $activeYear = AcademicYear::active();
        $suggestedMatricule = Student::generateMatricule();

        $preSelectedClass = $request->filled('class_id')
            ? ClassGroup::with('level.section', 'academicYear')->find($request->class_id)
            : null;

        $sectionsJson = Section::query()
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn ($section) => ['id' => $section->id, 'name' => $section->name])
            ->values()
            ->toArray();

        $classesJson = [];
        if ($activeYear) {
            $classes = ClassGroup::where('academic_year_id', $activeYear->id)
                ->with(['level.section'])
                ->orderBy('name')
                ->get();

            foreach ($classes as $classGroup) {
                $classesJson[] = [
                    'id' => $classGroup->id,
                    'full_name' => $classGroup->full_name,
                    'level_name' => $classGroup->level?->name,
                    'section_id' => $classGroup->level?->section_id,
                    'section_code' => $classGroup->level?->section?->code,
                    'section_name' => $classGroup->level?->section?->name,
                    'max_students' => $classGroup->max_students,
                    'students_count' => $classGroup->studentEnrollments()->where('status', 'active')->count(),
                ];
            }
        }

        $allClasses = ClassGroup::with('level.section', 'academicYear')
            ->whereHas('academicYear', fn ($query) => $query->where('id', '!=', $activeYear?->id))
            ->orderBy('name')
            ->get();

        return view('students.create', compact(
            'activeYear', 'suggestedMatricule', 'preSelectedClass',
            'sectionsJson', 'classesJson', 'allClasses'
        ));
    }
    public function store(StoreStudentRequest $request)
    {
        // Validation préalable des données critiques
        try {
            $class = ClassGroup::findOrFail($request->class_group_id);
            $academicYear = AcademicYear::findOrFail($request->academic_year_id);
            
            // Vérifier que la classe appartient à l'année
            if ($class->academic_year_id !== $academicYear->id) {
                return back()
                    ->withInput()
                    ->with('error', 'La classe sélectionnée n\'appartient pas à l\'année académique choisie.');
            }
        } catch (\Exception $e) {
            return back()
                ->withInput()
                ->with('error', 'Classe ou année académique invalide.');
        }

        $data = $request->except(['photo']);

        if (empty($data['matricule'])) {
            $data['matricule'] = Student::generateMatricule();
        }

        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')
                ->store('students/photos', 'public');
        }

        try {
            $student = DB::transaction(function () use ($request, $data, $class, $academicYear) {
                // 0. Vérifier que le matricule n'existe pas déjà dans les élèves existants (pas de soft delete, on utilise forceDelete)
                $existingStudent = Student::where('matricule', $data['matricule'])->first();
                
                if ($existingStudent) {
                    $currentEnrollment = $existingStudent->enrollments()
                        ->where('status', StudentEnrollment::STATUS_ACTIVE)
                        ->with('classGroup')
                        ->first();
                    
                    if ($currentEnrollment) {
                        throw new \Exception(
                            "Un élève avec le matricule '{$data['matricule']}' est déjà inscrit dans la classe {$currentEnrollment->classGroup->full_name}. "
                            . "Vous ne pouvez pas créer un doublon avec le même matricule."
                        );
                    } else {
                        throw new \Exception(
                            "Un élève avec le matricule '{$data['matricule']}' existe déjà dans le système. "
                            . "Vous ne pouvez pas créer un doublon."
                        );
                    }
                }

                // 1. Vérifier la capacité AVANT de créer l'élève
                try {
                    $this->enrollments->assertClassHasCapacity($class);
                } catch (\InvalidArgumentException $e) {
                    throw new \Exception('Classe pleine : ' . $e->getMessage());
                }

                // 2. Créer l'élève
                $student = Student::create($data);
                AuditLog::log('created', $student, [], $student->toArray());

                // 3. Vérifier qu'il n'existe pas d'inscription dupliquée
                try {
                    $this->enrollments->assertNoDuplicateEnrollment(
                        $student,
                        $request->academic_year_id
                    );
                } catch (\InvalidArgumentException $e) {
                    // Annuler la création de l'élève si inscription dupliquée
                    $student->delete();
                    throw new \Exception('Inscription dupliquée : ' . $e->getMessage());
                }

                // 4. Créer l'inscription
                $enrollment = StudentEnrollment::create([
                    'student_id'              => $student->id,
                    'academic_year_id'        => $request->academic_year_id,
                    'class_group_id'          => $request->class_group_id,
                    'enrollment_date'         => $request->enrollment_date,
                    'is_repeating'            => $request->boolean('is_repeating'),
                    'previous_class_group_id' => $request->boolean('is_repeating')
                        ? $request->class_group_id
                        : $request->previous_class_group_id,
                    'previous_class_label'    => $request->previous_class_label,
                    'origin_school'           => $request->origin_school,
                    'status'                  => StudentEnrollment::STATUS_ACTIVE,
                ]);
                AuditLog::log('enrolled', $enrollment);

                return $student;
            });
        } catch (\Exception $e) {
            // Nettoyer la photo si créée mais que la transaction a échoué
            if (!empty($data['photo']) && Storage::disk('public')->exists($data['photo'])) {
                Storage::disk('public')->delete($data['photo']);
            }
            
            return back()
                ->withInput()
                ->with('error', 'Erreur lors de l\'inscription : ' . $e->getMessage());
        }

        return redirect()
            ->route('students.show', $student)
            ->with('success',
                "{$student->full_name} ajouté(e) et inscrit(e) avec succès. "
                . "Matricule : {$student->matricule}");
    }

    // ── DÉTAIL ────────────────────────────────────────────────────────────
    public function show(Student $student)
    {
        $student->load([
            'enrollments' => fn($q) => $q
                ->with([
                    'classGroup.level.section',
                    'academicYear',
                    'absences' => fn($absenceQuery) => $absenceQuery
                        ->with(['classSubject.subject', 'recordedBy', 'timetableSlot'])
                        ->orderByDesc('absence_date'),
                ])
                ->orderByDesc('created_at'),
        ]);

        $activeYear       = $this->enrollments->activeYear();
        $activeEnrollment = $activeYear
            ? $this->enrollments->activeEnrollmentForYear($student, $activeYear->id)
            : null;

        if ($activeEnrollment) {
            $activeEnrollment->load([
                'classGroup.classSubjects' => fn ($query) => $query
                    ->where('is_active', true)
                    ->with('subject'),
                'grades' => fn ($query) => $query
                    ->with(['classSubject.subject', 'sequence'])
                    ->orderByDesc('updated_at'),
            ]);
        }

        if ($activeYear) {
            $activeYear->load('sequences');
        }

        $previousEnrollment = ($activeYear && ! $activeEnrollment)
            ? $this->enrollments->previousEnrollmentForRenewal($student, $activeYear)
            : null;
        $isEditable = $this->enrollments->isEditableInActiveYear($student);
        $canEnroll  = $this->enrollments->canEnrollInActiveYear($student);
        $transferClasses = $activeYear
            ? ClassGroup::where('academic_year_id', $activeYear->id)
                ->with([
                    'level.section',
                    'classSubjects' => fn ($query) => $query
                        ->where('is_active', true)
                        ->with('subject'),
                ])
                ->orderBy('name')
                ->get()
            : collect();

        $transferPreview = [
            'sourceSubjects' => $activeEnrollment?->classGroup?->classSubjects
                ->map(fn ($classSubject) => $classSubject->subject?->name_fr)
                ->filter()
                ->values()
                ->all() ?? [],
            'sourceGrades' => $activeEnrollment?->grades
                ->map(fn ($grade) => [
                    'subject' => $grade->classSubject?->subject?->name_fr,
                    'evaluation' => $grade->sequence?->label,
                    'grade' => $grade->grade !== null ? (string) $grade->grade : null,
                    'isAbsent' => (bool) $grade->is_absent,
                ])
                ->filter(fn ($grade) => filled($grade['subject']))
                ->values()
                ->all() ?? [],
            'targetClasses' => $transferClasses
                ->map(fn ($class) => [
                    'id' => $class->id,
                    'subjects' => $class->classSubjects
                        ->map(fn ($classSubject) => $classSubject->subject?->name_fr)
                        ->filter()
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];

        return view('students.show', compact(
            'student', 'activeEnrollment', 'previousEnrollment',
            'activeYear', 'isEditable', 'canEnroll', 'transferClasses', 'transferPreview'
        ));
    }

    // ── FORMULAIRE MODIFICATION ───────────────────────────────────────────
    public function edit(Student $student)
    {
        if (! $this->enrollments->activeYear()) {
            return redirect()->route('students.show', $student)
                ->with('error', 'Aucune année scolaire active. Modification impossible.');
        }

        if (! $this->enrollments->isEditableInActiveYear($student)) {
            return redirect()->route('students.show', $student)
                ->with('error', 'Cet élève est rattaché à une année clôturée. Aucune modification autorisée.');
        }

        return view('students.edit', compact('student'));
    }

    // ── MISE À JOUR ───────────────────────────────────────────────────────
    public function update(UpdateStudentRequest $request, Student $student)
    {
        $data = $request->except('photo');

        if ($request->hasFile('photo')) {
            if ($student->photo) {
                Storage::disk('public')->delete($student->photo);
            }
            $data['photo'] = $request->file('photo')
                ->store('students/photos', 'public');
        }

        $old = $student->toArray();
        $student->update($data);
        AuditLog::log('updated', $student, $old, $student->toArray());

        return redirect()
            ->route('students.show', $student)
            ->with('success', "Fiche de {$student->full_name} mise à jour.");
    }

    // ── SUPPRESSION PHOTO ─────────────────────────────────────────────────
    public function deletePhoto(Student $student)
    {
        if ($student->photo) {
            Storage::disk('public')->delete($student->photo);
            $student->update(['photo' => null]);
        }
        return back()->with('success', 'Photo supprimée.');
    }

    private function deleteStudentAndRelatedData(Student $student): void
    {
        if ($student->photo) {
            Storage::disk('public')->delete($student->photo);
        }

        $enrollmentIds = $student->enrollments()->pluck('id');

        // Supprimer tous les paiements liés aux inscriptions, y compris les paiements en bloc et leurs allocations
        if ($enrollmentIds->isNotEmpty()) {
            StudentPayment::whereIn('student_enrollment_id', $enrollmentIds)
                ->forceDelete();
        }

        // Supprimer toutes les inscriptions liées à l'élève
        $student->enrollments()->delete();

        // Supprimer l'élève lui-même (suppression permanente)
        $student->forceDelete();
    }

    // ── SUPPRESSION ───────────────────────────────────────────────────────
    public function destroy(Student $student)
    {
        $name = $student->full_name;
        $studentId = $student->id;

        try {
            DB::transaction(function () use ($student) {
                $this->deleteStudentAndRelatedData($student);
            });
        } catch (\Throwable $e) {
            return back()->with('error', 'Impossible de supprimer cet élève : ' . $e->getMessage());
        }

        AuditLog::log('deleted', null, ['name' => $name, 'id' => $studentId], []);

        return redirect()->route('students.index')
            ->with('success', "Élève {$name} supprimé(e) définitivement ainsi que ses inscriptions et données associées.");
    }

    // ── FORMULAIRE INSCRIPTION ────────────────────────────────────────────
    public function enroll(Student $student)
    {
        $activeYear = AcademicYear::active();

        if (! $activeYear) {
            return redirect()->route('students.show', $student)
                ->with('error', 'Aucune année scolaire active. Renouvellement impossible.');
        }

        if (! $this->enrollments->canEnrollInActiveYear($student)) {
            return redirect()->route('students.show', $student)
                ->with('error',
                    "{$student->full_name} est déjà inscrit(e) pour {$activeYear->label}.");
        }

        $previousEnrollment = $this->enrollments
            ->previousEnrollmentForRenewal($student, $activeYear);

        $existingEnrollment = $this->enrollments
            ->activeEnrollmentForYear($student, $activeYear->id);

        $repeatClasses = collect();
        $promotionClasses = collect();

        if ($previousEnrollment?->classGroup?->level) {
            $level = $previousEnrollment->classGroup->level;
            $repeatClasses    = $this->enrollments->classesForRepeat($level, $activeYear);
            $promotionClasses = $this->enrollments->classesForPromotion($level, $activeYear);
        }

        $allClasses = ClassGroup::with('level.section', 'academicYear')
            ->whereHas('academicYear', fn ($q) =>
                $q->where('id', '!=', $activeYear->id)
            )
            ->orderBy('name')->get();

        $sectionsJson = Section::with(['levels' => fn ($query) =>
            $query->orderBy('order_index')
        ])->orderBy('id')->get()->map(function ($section) {
            return [
                'id' => $section->id,
                'name' => $section->name,
                'levels' => $section->levels->map(fn ($level) => [
                    'id' => $level->id,
                    'name' => $level->name,
                ])->values()->toArray(),
            ];
        })->values()->toArray();

        $classesJson = [];
        $classes = ClassGroup::where('academic_year_id', $activeYear->id)
            ->with(['level.section'])
            ->get();

        foreach ($classes as $c) {
            $classesJson[] = [
                'id'             => $c->id,
                'full_name'      => $c->full_name,
                'level_id'       => $c->level_id,
                'level_order'    => $c->level?->order_index,
                'section_id'     => $c->level?->section_id,
                'max_students'   => $c->max_students,
                'students_count' => $c->studentEnrollments()
                    ->where('status', StudentEnrollment::STATUS_ACTIVE)
                    ->count(),
                'is_repeat'      => $repeatClasses->contains('id', $c->id),
                'is_promotion'   => $promotionClasses->contains('id', $c->id),
            ];
        }

        $school = \App\Models\SchoolSetting::instance();

        return view('students.enroll', compact(
            'student', 'activeYear', 'existingEnrollment', 'previousEnrollment', 'school',
            'allClasses', 'sectionsJson', 'classesJson',
            'repeatClasses', 'promotionClasses'
        ));
    }

    // ── ENREGISTREMENT INSCRIPTION ────────────────────────────────────────
    public function storeEnrollment(StoreEnrollmentRequest $request,
                                    Student $student)
    {
        $activeYear = AcademicYear::active();

        if (! $activeYear || (int) $request->academic_year_id !== $activeYear->id) {
            return back()->with('error',
                'Le renouvellement ne peut se faire que pour l\'année scolaire active.');
        }

        $class = ClassGroup::findOrFail($request->class_group_id);

        if ($class->academic_year_id !== $activeYear->id) {
            return back()->with('error',
                'La classe sélectionnée n\'appartient pas à l\'année active.');
        }

        try {
            DB::transaction(function () use ($request, $student, $class, $activeYear) {
                $this->enrollments->assertNoDuplicateEnrollment(
                    $student,
                    $activeYear->id
                );
                // ATTENTION: Limite de capacité RETIRÉE par choix du client (point 2 du feedback)
                // $this->enrollments->assertClassHasCapacity($class);

                $previousEnrollment = $this->enrollments
                    ->previousEnrollmentForRenewal($student, $activeYear);
                $previousClass = $previousEnrollment?->classGroup;

                if (! $previousClass) {
                    throw new \InvalidArgumentException(
                        'Aucune inscription précédente n’a été trouvée pour cet élève.'
                    );
                }

                $class->loadMissing('level.section');
                $previousClass->loadMissing('level.section');

                // Le renouvellement peut se faire dans une autre section.
                // Seul le même niveau caractérise un redoublement.
                $isRepeating = (int) $class->level_id === (int) $previousClass->level_id;
                $school = \App\Models\SchoolSetting::instance();

                $enrollment = StudentEnrollment::create([
                    'student_id'              => $student->id,
                    'academic_year_id'        => $activeYear->id,
                    'class_group_id'          => $request->class_group_id,
                    'enrollment_date'         => $request->enrollment_date,
                    'is_repeating'            => $isRepeating,
                    'previous_class_group_id' => $previousClass->id,
                    'previous_class_label'    => $previousClass->full_name,
                    'origin_school'           => $school->full_name,
                    'status'                  => StudentEnrollment::STATUS_ACTIVE,
                ]);

                AuditLog::log('enrolled', $enrollment);
            });
        } catch (\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('students.show', $student)
            ->with('success',
                "{$student->full_name} inscrit(e) en {$class->full_name} "
                . "pour {$activeYear->label}.");
    }

    public function updateEnrollmentDate(Request $request, StudentEnrollment $enrollment)
    {
        $data = $request->validate([
            'enrollment_date' => ['required', 'date'],
        ]);

        $old = $enrollment->toArray();
        $enrollment->update($data);
        AuditLog::log('updated', $enrollment, $old, $enrollment->fresh()->toArray());

        return back()->with('success', 'Date d\'inscription mise à jour.');
    }

    // ── TRANSFERT ─────────────────────────────────────────────────────────
    public function transfer(Request $request, StudentEnrollment $enrollment)
    {
        $request->validate([
            'new_class_id'    => ['required', 'exists:class_groups,id'],
            'transfer_reason' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $newClass = ClassGroup::findOrFail($request->new_class_id);

            if ((int) $newClass->id === (int) $enrollment->class_group_id) {
                return back()->with('error', 'La classe de destination doit être différente de la classe actuelle.');
            }

            if ($enrollment->status !== StudentEnrollment::STATUS_ACTIVE) {
                return back()->with('error', 'Seule une inscription active peut être transférée.');
            }

            DB::transaction(function () use ($request, $enrollment, $newClass) {
                $this->assertTransferTablesSupportTransactions();
                $activeYear = AcademicYear::active();
                if (! $activeYear || (int) $enrollment->academic_year_id !== (int) $activeYear->id
                    || (int) $newClass->academic_year_id !== (int) $activeYear->id) {
                    throw new \InvalidArgumentException('Le transfert est limité à l\'année scolaire active.');
                }

                if (StudentEnrollment::where('student_id', $enrollment->student_id)
                    ->where('academic_year_id', $activeYear->id)
                    ->where('id', '!=', $enrollment->id)
                    ->exists()) {
                    throw new \InvalidArgumentException('Cet élève possède déjà une autre inscription pour l\'année active.');
                }

                $this->enrollments->assertClassHasCapacity($newClass);

                InfirmaryVisit::where('student_id', $enrollment->student_id)
                    ->where('academic_year_id', $activeYear->id)
                    ->update([
                        'class_group_id' => $newClass->id,
                        'class_name'     => $newClass->full_name,
                    ]);

                $student = $enrollment->student;
                $oldEnrollmentData = $enrollment->toArray();
                $oldClass = $enrollment->classGroup;
                $oldGrades = Grade::with('classSubject.subject')
                    ->where('student_enrollment_id', $enrollment->id)
                    ->get();
                $oldPayments = StudentPayment::with('feeInstallment')
                    ->where('student_enrollment_id', $enrollment->id)
                    ->orderBy('id')
                    ->get();

                // Snapshot all enrollment-owned records before the cascade delete.
                $relatedRows = $this->snapshotTransferRows($enrollment->id);
                // The receipt number is globally unique. Remove the old payment
                // rows after loading them, so their exact receipt numbers can be
                // reused safely by restoreTransferPayments().
                DB::table('student_payments')
                    ->where('student_enrollment_id', $enrollment->id)
                    ->whereNotNull('parent_payment_id')
                    ->delete();
                DB::table('student_payments')
                    ->where('student_enrollment_id', $enrollment->id)
                    ->delete();
                // bulletin_sends references the enrollment without cascade delete.
                // Move its history after the replacement enrollment is created.
                if (Schema::hasTable('bulletin_sends')) {
                    DB::table('bulletin_sends')
                        ->where('student_enrollment_id', $enrollment->id)
                        ->delete();
                }
                $enrollment->delete();

                $newEnrollment = StudentEnrollment::create([
                    'student_id'              => $student->id,
                    'academic_year_id'        => $activeYear->id,
                    'class_group_id'          => $newClass->id,
                    'enrollment_date'         => $enrollment->enrollment_date?->toDateString() ?? now()->toDateString(),
                    'is_repeating'            => $enrollment->is_repeating,
                    'previous_class_group_id' => $oldClass?->id,
                    'previous_class_label'    => $oldClass?->full_name,
                    'origin_school'           => $enrollment->origin_school,
                    'status'                  => StudentEnrollment::STATUS_ACTIVE,
                    'transfer_date'           => now()->toDateString(),
                    'transfer_destination'   => $newClass->full_name,
                ]);

                $this->restoreTransferGrades($oldGrades, $newEnrollment, $newClass);
                $this->restoreTransferRows($newEnrollment, $newClass, $relatedRows);

                $this->restoreTransferPayments($newEnrollment, $newClass, $oldPayments);

                AuditLog::log('transferred', $newEnrollment, $oldEnrollmentData, $newEnrollment->toArray());
                return;

                /* Legacy destructive transfer implementation kept out of the execution path.
                $this->enrollments->assertClassHasCapacity($newClass);

                $student = $enrollment->student;
                $oldStudentFullName = $student->full_name;
                $photoPath = null;

                // ─── ÉTAPE 1 : Sauvegarder toutes les données avant suppression ───────
                if ($student->photo) {
                    $photoPath = 'students/photos/' . Str::uuid() . '-' . basename($student->photo);
                    Storage::disk('public')->copy($student->photo, $photoPath);
                }

                $studentData = [
                    'matricule'             => $student->matricule,
                    'first_name'            => $student->first_name,
                    'last_name'             => $student->last_name,
                    'gender'                => $student->gender,
                    'date_of_birth'         => $student->date_of_birth,
                    'place_of_birth'        => $student->place_of_birth,
                    'birth_certificate_number' => $student->birth_certificate_number,
                    'nationality'           => $student->nationality,
                    'photo'                 => $photoPath,
                    'father_name'           => $student->father_name,
                    'father_phone'          => $student->father_phone,
                    'mother_name'           => $student->mother_name,
                    'mother_phone'          => $student->mother_phone,
                    'guardian_name'         => $student->guardian_name,
                    'guardian_phone'        => $student->guardian_phone,
                    'guardian_relationship' => $student->guardian_relationship,
                    'address'               => $student->address,
                ];

                $enrollmentData = [
                    'academic_year_id'        => $enrollment->academic_year_id,
                    'class_group_id'          => $newClass->id,
                    'enrollment_date'         => $enrollment->enrollment_date?->toDateString() ?? now()->toDateString(),
                    'is_repeating'            => $enrollment->is_repeating,
                    'previous_class_group_id' => $enrollment->class_group_id,
                    'previous_class_label'    => $enrollment->classGroup?->full_name,
                    'origin_school'           => $enrollment->origin_school,
                    'status'                  => StudentEnrollment::STATUS_ACTIVE,
                ];

                // ─── ÉTAPE 2 : Supprimer complètement l'ancien élève ──────────────────
                // (inscriptions, paiements, reçus de paiement, l'élève lui-même)
                $this->deleteStudentAndRelatedData($student);

                // ─── ÉTAPE 3 : Créer le nouvel élève avec les données sauvegardées ───
                $newStudent = Student::create($studentData);

                // ─── ÉTAPE 4 : Inscrire le nouvel élève dans la classe cible ────────
                StudentEnrollment::create([
                    'student_id' => $newStudent->id,
                    ...$enrollmentData,
                ]);

                AuditLog::log('transferred', $enrollment); */
            });
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            return back()->with('error', 'Impossible de transférer cet élève : ' . $e->getMessage());
        }

        return redirect()->route('students.index')->with('success',
            "L'élève a été transféré avec succès dans la nouvelle classe.");
    }

    private function restoreTransferGrades($grades, StudentEnrollment $newEnrollment, ClassGroup $newClass): void
    {
        $targetSubjectsByName = [];
        foreach ($newClass->classSubjects()->where('is_active', true)->with('subject')->get() as $classSubject) {
            $name = $this->normalizeSubjectName($classSubject->subject?->name_fr);
            if ($name !== '' && ! array_key_exists($name, $targetSubjectsByName)) {
                $targetSubjectsByName[$name] = $classSubject;
            }
        }

        $gradesToInsert = [];
        foreach ($grades as $grade) {
            $name = $this->normalizeSubjectName($grade->classSubject?->subject?->name_fr);
            $targetSubject = $targetSubjectsByName[$name] ?? null;
            if (! $targetSubject) {
                continue;
            }

            $attributes = $grade->getAttributes();
            unset($attributes['id']);
            $attributes['student_enrollment_id'] = $newEnrollment->id;
            $attributes['class_subject_id'] = $targetSubject->id;
            $gradesToInsert[] = $attributes;
        }

        if ($gradesToInsert !== []) {
            Grade::insert($gradesToInsert);
        }
    }

    private function normalizeSubjectName(?string $name): string
    {
        $normalized = preg_replace('/\s+/u', ' ', trim((string) $name));

        return mb_strtolower($normalized ?? '', 'UTF-8');
    }

    // ── CHANGEMENT DE STATUT ──────────────────────────────────────────────
    /**
     * Capture and restore every active-year record owned by an enrollment.
     */
    private function snapshotTransferRows(int $enrollmentId): array
    {
        $tables = [
            'discipline_incidents', 'discipline_records', 'bulletin_sends',
        ];

        $rows = [];
        foreach ($tables as $table) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)
                || !\Illuminate\Support\Facades\Schema::hasColumn($table, 'student_enrollment_id')) {
                continue;
            }

            $rows[$table] = DB::table($table)
                ->where('student_enrollment_id', $enrollmentId)
                ->get()->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    }

    private function assertTransferTablesSupportTransactions(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach ([
            'students', 'student_enrollments', 'student_payments',
            'student_subjects', 'grades', 'absences', 'bulletin_reports',
            'manual_insolvables', 'discipline_incidents', 'discipline_records',
            'infirmary_visits', 'bulletin_sends',
        ] as $table) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                continue;
            }

            $engine = DB::table('information_schema.tables')
                ->where('TABLE_SCHEMA', DB::getDatabaseName())
                ->where('TABLE_NAME', $table)
                ->value('ENGINE');

            if (strtolower((string) $engine) !== 'innodb') {
                throw new \InvalidArgumentException(
                    'Le transfert est temporairement indisponible : la table ' . $table
                    . ' doit être convertie en InnoDB. Exécutez php artisan migrate.'
                );
            }
        }
    }

    private function restoreTransferRows(
        StudentEnrollment $newEnrollment,
        ClassGroup $newClass,
        array $rows
    ): void {
        foreach ($rows as $table => $tableRows) {
            if (!in_array($table, ['discipline_incidents', 'discipline_records', 'bulletin_sends'], true)) {
                continue;
            }

            foreach ($tableRows as $row) {
                unset($row['id']);
                $row['student_enrollment_id'] = $newEnrollment->id;
                if ($table === 'bulletin_sends') {
                    // The old bulletin report belongs to the deleted enrollment.
                    $row['bulletin_report_id'] = null;
                }
                if (array_key_exists('class_group_id', $row)) {
                    $row['class_group_id'] = $newClass->id;
                }
                DB::table($table)->insert($row);
            }
        }

    }

    private function restoreTransferPayments(
        StudentEnrollment $enrollment,
        ClassGroup $class,
        $oldPayments
    ): void {
        if ($oldPayments->isEmpty()) {
            return;
        }

        $feeStructure = $class->feeStructures()->with('installments')->first();
        if (! $feeStructure) {
            throw new \InvalidArgumentException('Aucune structure de frais n\'est configurée pour la classe cible.');
        }

        $installments = $feeStructure->installments->sortBy('installment_number')->values();
        $remainingByInstallment = $installments->mapWithKeys(
            fn ($installment) => [(int) $installment->id => (int) $installment->amount]
        )->all();

        // Only root rows represent payments visible to the parent. Allocation
        // children must not become additional payments after the transfer.
        foreach ($oldPayments->sortBy('id')->whereNull('parent_payment_id') as $payment) {
            $sourceDate = $payment->payment_date ?: $payment->created_at;
            if (! $sourceDate) {
                throw new \InvalidArgumentException('La date du paiement d\'origine est introuvable.');
            }
            $paymentDate = \Illuminate\Support\Carbon::parse($sourceDate)->toDateString();
            $sourceTimestamp = $payment->created_at
                ? \Illuminate\Support\Carbon::parse($payment->created_at)->format('Y-m-d H:i:s')
                : $paymentDate . ' 00:00:00';

            $this->createTransferBulkPayment(
                $enrollment,
                $class,
                (int) $payment->amount_paid,
                (int) $payment->scholarship_amount,
                $paymentDate,
                $sourceTimestamp,
                (string) ($payment->payment_method ?: 'cash'),
                $payment->recorded_by ? (int) $payment->recorded_by : null,
                $payment->reference,
                $payment->notes,
                $remainingByInstallment
            );
        }
    }

    private function createTransferBulkPayment(
        StudentEnrollment $enrollment,
        ClassGroup $class,
        int $amountPaid,
        int $scholarshipAmount,
        string $paymentDate,
        string $sourceTimestamp,
        string $paymentMethod,
        ?int $recordedBy,
        ?string $reference,
        ?string $notes,
        array &$remainingByInstallment
    ): StudentPayment {
        $feeStructure = $class->feeStructures()->with('installments')->first();
        if (! $feeStructure) {
            throw new \InvalidArgumentException('Aucune structure de frais n\'est configurée pour la classe cible.');
        }

        $coverage = $amountPaid + $scholarshipAmount;
        $totalDue = (int) $feeStructure->installments->sum('amount');
        $remainingTotal = array_sum($remainingByInstallment);
        if ($coverage > $remainingTotal) {
            throw new \InvalidArgumentException('Les montants déjà versés dépassent les frais de la classe cible.');
        }

        $bulkPayment = StudentPayment::create([
            'student_enrollment_id' => $enrollment->id,
            'fee_installment_id'    => null,
            'amount_paid'           => $amountPaid,
            'scholarship_amount'    => $scholarshipAmount,
            'payment_date'          => $paymentDate,
            'payment_method'        => $paymentMethod,
            'reference'             => $reference,
            'receipt_number'        => StudentPayment::generateReceiptNumber(),
            'recorded_by'           => $recordedBy,
            'notes'                 => $notes ?: 'Report du paiement lors d\'un transfert',
            'is_bulk'               => true,
        ]);

        DB::table('student_payments')->where('id', $bulkPayment->id)->update([
            'created_at' => $sourceTimestamp,
            'updated_at' => $sourceTimestamp,
        ]);

        $remainingScholarship = $scholarshipAmount;
        $allocated = 0;
        $index = 0;
        foreach ($feeStructure->installments->sortBy('installment_number') as $installment) {
            if ($allocated >= $coverage) {
                break;
            }

            $installmentRemaining = (int) ($remainingByInstallment[$installment->id] ?? 0);
            if ($installmentRemaining <= 0) {
                continue;
            }

            $need = min($installmentRemaining, $coverage - $allocated);
            $useScholarship = min($need, $remainingScholarship);
            $useCash = $need - $useScholarship;
            $index++;

            StudentPayment::create([
                'student_enrollment_id' => $enrollment->id,
                'parent_payment_id'     => $bulkPayment->id,
                'fee_installment_id'    => $installment->id,
                'amount_paid'           => $useCash,
                'scholarship_amount'    => $useScholarship,
                'payment_date'          => $paymentDate,
                'payment_method'        => $paymentMethod,
                'reference'             => null,
                'receipt_number'        => $bulkPayment->receipt_number . '-A' . $index,
                'recorded_by'           => $recordedBy,
                'notes'                 => 'Report du paiement lors d\'un transfert',
                'is_bulk'               => false,
            ]);

            DB::table('student_payments')
                ->where('receipt_number', $bulkPayment->receipt_number . '-A' . $index)
                ->update([
                    'created_at' => $sourceTimestamp,
                    'updated_at' => $sourceTimestamp,
                ]);

            $allocated += $need;
            $remainingScholarship -= $useScholarship;
            $remainingByInstallment[$installment->id] -= $need;
        }

        if ($allocated < $coverage) {
            throw new \InvalidArgumentException('Les montants déjà versés dépassent les frais de la classe cible.');
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('student_payments', 'snapshot_total_due')) {
            $visible = StudentPayment::visible()->where('student_enrollment_id', $enrollment->id);
            $totalPaid = (int) (clone $visible)->sum('amount_paid');
            $totalScholarship = (int) (clone $visible)->sum('scholarship_amount');
            $bulkPayment->forceFill([
                'snapshot_total_due'       => $totalDue,
                'snapshot_total_paid'      => $totalPaid,
                'snapshot_total_remaining' => max(0, $totalDue - $totalPaid - $totalScholarship),
            ])->saveQuietly();

            DB::table('student_payments')->where('id', $bulkPayment->id)->update([
                'created_at' => $sourceTimestamp,
                'updated_at' => $sourceTimestamp,
            ]);
        }

        return $bulkPayment;
    }


    public function updateStatus(Request $request,
                                  StudentEnrollment $enrollment)
    {
        $request->validate([
            'status' => ['required',
                         'in:active,transferred,withdrawn,excluded'],
        ]);

        $enrollment->update(['status' => $request->status]);
        AuditLog::log('status_changed', $enrollment);

        $labels = [
            'active'      => 'Actif(ve)',
            'transferred' => 'Transféré(e)',
            'withdrawn'   => 'Retiré(e)',
            'excluded'    => 'Exclu(e)',
        ];

        return back()->with('success',
            "Statut de {$enrollment->student->full_name} : "
            . $labels[$request->status]);
    }
}
