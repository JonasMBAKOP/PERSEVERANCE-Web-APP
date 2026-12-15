<?php

namespace App\Http\Controllers;

use App\Models\BulkDocumentExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BulkDocumentExportController extends Controller
{
    public function status(BulkDocumentExport $export): JsonResponse
    {
        $this->authorizeOwner($export);

        return response()->json([
            'status' => $export->status,
            'processed' => $export->processed_students,
            'total' => $export->total_students,
            'error' => $export->status === 'failed' ? $export->error_message : null,
            'open_url' => $export->status === 'completed'
                ? route('bulk-exports.open', $export)
                : null,
        ]);
    }

    public function open(BulkDocumentExport $export): StreamedResponse
    {
        $this->authorizeOwner($export);
        abort_unless($export->status === 'completed' && $export->output_path, 404);

        $path = Storage::disk('local')->path($export->output_path);
        abort_unless(is_file($path), 404);

        return response()->stream(static function () use ($path): void {
            readfile($path);
        }, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function authorizeOwner(BulkDocumentExport $export): void
    {
        abort_unless((int) $export->user_id === (int) Auth::id(), 404);
    }
}