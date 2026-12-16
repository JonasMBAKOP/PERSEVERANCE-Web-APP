<?php

namespace App\Jobs;

use App\Http\Controllers\BulletinController;
use App\Http\Controllers\LivretController;
use App\Models\AuditLog;
use App\Models\BulkDocumentExport;
use App\Models\ClassGroup;
use App\Models\StudentEnrollment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateBulkDocumentExport implements ShouldQueue
{
    private const APPEND_BATCH_SIZE = 5;

    private const PROGRESS_UPDATE_INTERVAL = 5;

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public string $exportId)
    {
    }

    public function handle(): void
    {
        $export = BulkDocumentExport::findOrFail($this->exportId);
        $export->update(['status' => 'processing', 'error_message' => null]);
        $path = 'bulk-exports/' . $export->id . '.html';

        try {
            set_time_limit(1800);
            $classGroup = ClassGroup::with(['level.section', 'academicYear'])
                ->findOrFail($export->class_group_id);

            $enrollmentQuery = StudentEnrollment::where([
                'class_group_id' => $classGroup->id,
                'academic_year_id' => $classGroup->academic_year_id,
                'status' => StudentEnrollment::STATUS_ACTIVE,
            ])->with([
                'student',
                'classGroup.level.section',
                'classGroup.academicYear',
                'classGroup.titularStaff',
                'academicYear',
            ]);

            if ($export->student_ids !== null) {
                $enrollmentQuery->whereIn('id', $export->student_ids);
            }

            $enrollments = $enrollmentQuery->get();
            $isBulletinExport = $export->document_type === 'bulletins';
            $isHonorRollExport = $export->document_type === 'honor_rolls';
            $bulletinController = $isBulletinExport || $isHonorRollExport
                ? app(BulletinController::class)
                : null;

            if ($isBulletinExport || $isHonorRollExport) {
                $enrollments = $bulletinController->sortEnrollmentsByMerit(
                    $enrollments,
                    $classGroup,
                    (string) $export->period_type,
                    $export->sequence_id ? (int) $export->sequence_id : null,
                    $export->trimester_id ? (int) $export->trimester_id : null
                );
            } else {
                $enrollments = $enrollments->sortBy('student.last_name')->values();
            }

            $total = $enrollments->count();
            if ($total === 0) {
                throw new \RuntimeException('Aucun élève inscrit actif n’a été trouvé pour cette génération.');
            }
            $export->update(['total_students' => $total]);

            $livretController = $export->document_type === 'livrets'
                ? app(LivretController::class)
                : null;
            if ($isBulletinExport) {
                $wrapper = view('bulletins.bulk-print', [
                    'bulletins' => collect(),
                    'classGroup' => $classGroup,
                ])->render();
            } elseif ($isHonorRollExport) {
                $wrapper = view('honor-rolls.bulk-print', [
                    'isAnglophone' => $classGroup->level?->section?->isAnglophone() ?? false,
                ])->render();
            } else {
                $wrapper = view('livrets.bulk', [
                    'livrets' => collect(),
                    'livretsCount' => $total,
                    'classGroup' => $classGroup,
                ])->render();
            }
            $marker = '<!-- bulk-document-pages -->';
            if (! str_contains($wrapper, $marker)) {
                throw new \RuntimeException('Le modèle d’impression ne contient pas le marqueur de pages.');
            }
            [$header, $footer] = explode($marker, $wrapper, 2);

            if (! Storage::disk('local')->put($path, $header)) {
                throw new \RuntimeException('Le document temporaire n’a pas pu être créé.');
            }

            $generatedDocuments = 0;
            $pendingPages = '';
            $pendingPageCount = 0;
            foreach ($enrollments as $index => $enrollment) {
                $processed = $index + 1;
                if ($isBulletinExport || $isHonorRollExport) {
                    $document = $bulletinController->buildBulletinData(
                        $enrollment,
                        (string) $export->period_type,
                        $export->sequence_id ? (int) $export->sequence_id : null,
                        $export->trimester_id ? (int) $export->trimester_id : null,
                        false,
                        true
                    );
                    if ($isHonorRollExport) {
                        $average = $document['average'];
                        if ($average === null || $average < BulletinController::HONOR_ROLL_MINIMUM) {
                            if ($processed % self::PROGRESS_UPDATE_INTERVAL === 0 || $processed === $total) {
                                $export->update(['processed_students' => $processed]);
                            }
                            continue;
                        }

                        $page = view('honor-rolls.partials.certificate', $document)->render();
                    } else {
                        $page = view('bulletins.partials.pdf-page', $document)->render();
                    }
                } else {
                    $document = $livretController->buildLivretData($enrollment);
                    $page = view('livrets.partials.livret-page', $document + ['forPdf' => false])->render();
                }

                $pendingPages .= $page;
                $pendingPageCount++;
                if ($pendingPageCount >= self::APPEND_BATCH_SIZE) {
                    if (! Storage::disk('local')->append($path, $pendingPages)) {
                        throw new \RuntimeException('Un groupe de pages n’a pas pu être ajouté au document.');
                    }
                    $pendingPages = '';
                    $pendingPageCount = 0;
                }
                $generatedDocuments++;
                if ($processed % self::PROGRESS_UPDATE_INTERVAL === 0 || $processed === $total) {
                    $export->update(['processed_students' => $processed]);
                }
            }

            if ($pendingPages !== '' && ! Storage::disk('local')->append($path, $pendingPages)) {
                throw new \RuntimeException('Le dernier groupe de pages n’a pas pu être ajouté au document.');
            }

            if ($isHonorRollExport && $generatedDocuments === 0) {
                Storage::disk('local')->delete($path);
                $export->update([
                    'status' => 'failed',
                    'processed_students' => $total,
                    'error_message' => 'Aucun élève sélectionné ne remplit la condition du tableau d’honneur (moyenne minimale de '
                        . number_format(BulletinController::HONOR_ROLL_MINIMUM, 2, ',', ' ') . '/20).',
                ]);
                return;
            }

            if ($isBulletinExport) {
                AuditLog::log('bulletins_generated', $classGroup);
            }

            if (! Storage::disk('local')->append($path, $footer)) {
                throw new \RuntimeException('Le document final n’a pas pu être fermé correctement.');
            }

            $export->update([
                'status' => 'completed',
                'processed_students' => $total,
                'output_path' => $path,
                'completed_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            $export->update([
                'status' => 'failed',
                'error_message' => 'La génération a échoué. Réessayez ou contactez l’administrateur.',
            ]);
            Log::error('Bulk document export failed.', [
                'export_id' => $export->id,
                'document_type' => $export->document_type,
                'exception' => $exception,
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        BulkDocumentExport::whereKey($this->exportId)->update([
            'status' => 'failed',
            'error_message' => 'La génération a échoué. Réessayez ou contactez l’administrateur.',
        ]);
    }
}