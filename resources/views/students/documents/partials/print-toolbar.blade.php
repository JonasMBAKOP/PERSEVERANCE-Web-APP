<div class="no-print" style="text-align:center;padding:14px;background:#f0f2f5;border-bottom:1px solid #ddd;">
    <button type="button" onclick="window.print()"
            style="background:#1A3A6B;color:#fff;border:none;padding:9px 20px;
                   border-radius:6px;font-weight:700;cursor:pointer;font-size:13px;">
        <svg class="inline h-3.5 w-3.5 mr-1 align-[-2px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 9V4h12v5M6 18H5a2 2 0 01-2-2v-5a2 2 0 012-2h14a2 2 0 012 2v5a2 2 0 01-2 2h-1M7 14h10v6H7z"/></svg>{{ ($isAnglophone ?? false) ? 'Print / Save as PDF' : 'Imprimer / Enregistrer en PDF' }}
    </button>
    <button type="button" onclick="window.close(); setTimeout(() => { if (!window.closed) window.history.back(); }, 50);"
            style="background:#fff;color:#1A3A6B;border:1px solid #1A3A6B;padding:10px 18px;
                   border-radius:6px;font-weight:600;cursor:pointer;font-size:13px;margin-left:8px;">
        {{ ($isAnglophone ?? false) ? 'Close' : 'Fermer' }}
    </button>
</div>
