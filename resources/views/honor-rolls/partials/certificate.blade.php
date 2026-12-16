@php
    $logoSrc = $school->logo
        ? \App\Support\InlineImage::fromPublicDisk($school->logo)
        : null;
    if (! $logoSrc && file_exists(public_path('images/logo.jpg'))) {
        $logoSrc = \App\Support\InlineImage::fromAbsolutePath(public_path('images/logo.jpg'));
    }
    $sealSrc = $school->signature_seal
        ? \App\Support\InlineImage::fromPublicDisk($school->signature_seal)
        : null;
    $isAnglophone = $classGroup->level?->section?->isAnglophone() ?? false;
    $schoolName = $isAnglophone
        ? ($school->full_name_en ?: $school->full_name)
        : $school->full_name;
    $schoolMotto = $isAnglophone ? $school->motto_en : $school->motto;
    $rank = $rankInfo['rank'] ?? null;
    $rankNumber = $rank === null ? null : (int) $rank;
    $rankLabel = $rankNumber === null ? '—' : ($rankNumber === 1 ? '1er' : $rankNumber . 'e');
    $englishRankLabel = '—';
    if ($rankNumber !== null) {
        $lastTwoDigits = $rankNumber % 100;
        $suffix = in_array($lastTwoDigits, [11, 12, 13], true)
            ? 'th'
            : match ($rankNumber % 10) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th',
            };
        $englishRankLabel = $rankNumber . $suffix;
    }

    $displayPeriodLabel = (string) $periodLabel;
    $academicYearLabel = (string) ($academicYear->label ?? '—');
    if ($isAnglophone) {
        $displayPeriodLabel = preg_replace('/^(?:Séquence|Sequence)\s*/iu', 'Sequence ', $displayPeriodLabel) ?? $displayPeriodLabel;
        $displayPeriodLabel = preg_replace('/^(?:Trimestre|Trimester|Term)\s*/iu', 'Term ', $displayPeriodLabel) ?? $displayPeriodLabel;
        $normalizedYearLabel = trim(preg_replace(
            '/^(?:Année(?:\s+scolaire)?|Academic\s+Year|School\s+Year|Year)\s*/iu',
            '',
            $academicYearLabel
        ) ?? $academicYearLabel);
        $academicYearLabel = $normalizedYearLabel !== '' ? $normalizedYearLabel : '—';
    }
@endphp

<section class="honor-certificate">
    <div class="honor-frame" aria-hidden="true">
        <span class="honor-frame-corner honor-frame-top-left">❧<span>✿</span>❦</span>
        <span class="honor-frame-corner honor-frame-top-right">❦<span>✿</span>❧</span>
        <span class="honor-frame-corner honor-frame-bottom-left">❦<span>✿</span>❧</span>
        <span class="honor-frame-corner honor-frame-bottom-right">❧<span>✿</span>❦</span>
        <span class="honor-frame-medallion honor-frame-top">❧ <span>✥</span> ❧</span>
        <span class="honor-frame-medallion honor-frame-bottom">❧ <span>✥</span> ❧</span>
        <span class="honor-frame-medallion honor-frame-left">❧<br><span>✥</span><br>❧</span>
        <span class="honor-frame-medallion honor-frame-right">❧<br><span>✥</span><br>❧</span>
    </div>
    <div class="honor-seal">
        @if($sealSrc)
            <img src="{{ $sealSrc }}" alt="{{ $isAnglophone ? 'School seal' : 'Cachet de l’établissement' }}">
        @else
            <svg width="92" height="48" viewBox="0 0 82 42" role="img" aria-label="{{ $isAnglophone ? 'School seal placeholder' : 'Emplacement du cachet de l’établissement' }}">
                <circle cx="41" cy="21" r="18" fill="#F3F4F6" stroke="#9CA3AF" stroke-width="1.5"/>
                <circle cx="41" cy="21" r="13" fill="none" stroke="#CBD5E1" stroke-width="1"/>
                <text x="41" y="24" text-anchor="middle" font-size="7" font-weight="700" fill="#6B7280">{{ $isAnglophone ? 'SEAL' : 'CACHET' }}</text>
            </svg>
        @endif
    </div>
    <header>
        @if($logoSrc)
            <img class="honor-logo" src="{{ $logoSrc }}" alt="{{ $isAnglophone ? 'School logo' : 'Logo de l’établissement' }}">
        @endif
        <h2 class="honor-school-name">{{ $schoolName }}</h2>
        @if($schoolMotto)
            <div class="honor-motto">{{ $schoolMotto }}</div>
        @endif
        <span class="honor-period-label">{{ $isAnglophone ? 'Awarded for' : 'Inscrit(e) Au' }}</span>
        <h1 class="honor-title">{{ $isAnglophone ? 'HONOR ROLL' : 'TABLEAU D’HONNEUR' }}</h1>
    </header>

    <p class="honor-description">
        @if($isAnglophone)
            From the class of <span class="honor-value">{{ $classGroup->full_name }}</span>, student
            <span class="honor-value">{{ $enrollment->student->full_name }}</span> achieved an average of
            <span class="honor-value">{{ number_format((float) $average, 2, '.', ',') }}/20</span>
            @if($appreciation)
                with the distinction <span class="honor-value">&lt;&lt;{{ $appreciation->code }}&gt;&gt;</span>
            @endif
            and ranked <span class="honor-value">{{ $englishRankLabel }}</span> in the class
            @if($type === 'annuel')
                at the end of the academic year
            @else
                for the period of <span class="honor-value">{{ $displayPeriodLabel }}</span> in the academic year
            @endif
            <span class="honor-year-value">{{ $academicYearLabel }}</span>.
        @else
            De la classe de <span class="honor-value">{{ $classGroup->full_name }}</span>, l’élève
            <span class="honor-value">{{ $enrollment->student->full_name }}</span> a obtenu une moyenne de
            <span class="honor-value">{{ number_format((float) $average, 2, ',', ' ') }}/20</span>
            @if($appreciation)
                avec la mention <span class="honor-value"> &lt;&lt;{{ $appreciation->code }}&gt;&gt; </span>
            @endif
            et est classé(e) <span class="honor-value">{{ $rankLabel }}(e)</span> de la classe
            @if($type === 'annuel')
                au terme de l’année scolaire
            @else
                pour la période de <span class="honor-value">{{ $periodLabel }}</span> de l’année scolaire
            @endif
            <span class="honor-year-value">{{ $academicYear->label ?? '—' }}</span>.
        @endif
    </p>

    <footer class="honor-bottom">
        <div class="honor-awards">
            <div class="honor-award">
                <span class="honor-check">{{ $average >= $encouragementMinimum ? '✓' : '' }}</span>
                <span>ENCOURAGEMENT</span>
            </div>
            <div class="honor-award">
                <span class="honor-check">{{ $average >= $congratulationsMinimum ? '✓' : '' }}</span>
                <span>{{ $isAnglophone ? 'CONGRATULATIONS' : 'FÉLICITATIONS' }}</span>
            </div>
        </div>

        <div>
            @if($studentPhoto)
                <img class="honor-student-photo" src="{{ $studentPhoto }}" alt="{{ $isAnglophone ? 'Student photo' : 'Photo de l’élève' }}">
            @endif
        </div>

        <div class="honor-signature">
            <div>
                @if($isAnglophone)
                    {{ $school->city ? $school->city . ', ' : '' }}{{ now()->locale('en')->translatedFormat('F j, Y') }}
                @else
                    {{ $school->city ? $school->city . ', ' : '' }}le {{ now()->format('d/m/Y') }}
                @endif
            </div>
            <div class="honor-principal">{{ $isAnglophone ? 'THE DIRECTION' : 'LA DIRECTION' }}</div>
        </div>
    </footer>
</section>
