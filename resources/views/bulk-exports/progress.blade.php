@extends('layouts.app')

@section('title', 'Préparation du document')
@section('page-title', 'Préparation du document')
@section('page-subtitle', match($export->document_type) {
    'bulletins' => 'Bulletins scolaires',
    'honor_rolls' => 'Tableaux d’honneur',
    default => 'Livrets scolaires',
})

@section('content')
<div class="mx-auto max-w-2xl py-8" x-data="bulkExportProgress(@js(route('bulk-exports.status', $export)), @js(route('bulk-exports.open', $export)))" x-init="poll()">
    <div class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
        <div class="flex items-start gap-4">
            <div class="mt-0.5 flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-blue-50 text-blue-700">
                <svg x-show="status !== 'completed' && status !== 'failed'" class="h-5 w-5 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                </svg>
                <svg x-show="status === 'completed'" x-cloak class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path>
                </svg>
                <svg x-show="status === 'failed'" x-cloak class="h-5 w-5 text-red-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
                </svg>
            </div>
            <div class="min-w-0 flex-1">
                <h2 class="text-base font-bold text-gray-900" x-text="heading"></h2>
                <p class="mt-1 text-sm text-gray-600" x-text="message"></p>
            </div>
        </div>

        <div x-show="status !== 'failed'" class="mt-6">
            <div class="mb-2 flex items-center justify-between text-xs font-medium text-gray-500">
                <span x-text="status === 'queued' ? 'Dans la file d’attente' : (processed + ' / ' + total + ' élèves traités')"></span>
                <span x-text="progress + '%' "></span>
            </div>
            <div class="h-2 overflow-hidden rounded-full bg-gray-100" role="progressbar" :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full rounded-full bg-blue-700 transition-all duration-500" :style="'width:' + progress + '%' "></div>
            </div>
        </div>

        <div x-show="status === 'failed'" x-cloak class="mt-5 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800" x-text="error"></div>

        <div class="mt-6 border-t border-gray-100 pt-4 text-xs text-gray-500">
            La génération continue en arrière-plan. Vous pouvez laisser cet onglet ouvert; le document s’ouvrira dès qu’il sera prêt.
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
function bulkExportProgress(statusUrl, openUrl) {
    return {
        status: 'queued',
        processed: 0,
        total: 0,
        error: '',
        heading: 'Votre document est en préparation',
        message: 'Cette opération peut prendre quelques minutes pour une classe à fort effectif.',
        get progress() {
            return this.total > 0 ? Math.min(100, Math.round((this.processed / this.total) * 100)) : 0;
        },
        async poll() {
            try {
                const response = await fetch(statusUrl, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                if (!response.ok) throw new Error('Impossible de récupérer l’état de la génération.');

                const data = await response.json();
                this.status = data.status;
                this.processed = data.processed || 0;
                this.total = data.total || 0;

                if (data.status === 'completed') {
                    this.heading = 'Document prêt';
                    this.message = 'Ouverture du document imprimable…';
                    window.location.replace(openUrl);
                    return;
                }
                if (data.status === 'failed') {
                    this.heading = 'La génération a échoué';
                    this.message = 'Le document n’a pas pu être préparé.';
                    this.error = data.error || this.message;
                    return;
                }

                this.heading = data.status === 'processing' ? 'Génération en cours' : 'En attente du worker';
                this.message = data.status === 'processing'
                    ? 'Les éléments sont assemblés en arrière-plan.'
                    : 'La tâche démarrera dès que le worker de file sera disponible.';
            } catch (error) {
                this.message = error.message || 'Connexion interrompue; nouvelle tentative en cours.';
            }

            window.setTimeout(() => this.poll(), 3000);
        },
    };
}
</script>
@endpush