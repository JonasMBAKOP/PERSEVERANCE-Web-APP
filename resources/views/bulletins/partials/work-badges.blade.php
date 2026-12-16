@php
    $workItems = [
        [
            'fr' => "Tableau d'honneur",
            'en' => 'Honor Roll',
            'active' => $average >= $honorRollMinimum,
            'activeStyle' => 'background:#FEF3C7;border-color:#D97706;',
        ],
        [
            'fr' => 'Encouragement',
            'en' => 'Encouragement',
            'active' => $average >= $encouragementMinimum,
            'activeStyle' => 'background:#D1FAE5;border-color:#059669;',
        ],
        [
            'fr' => 'Félicitations',
            'en' => 'Congratulations',
            'active' => $average >= $congratulationsMinimum,
            'activeStyle' => 'background:#EDE9FE;border-color:#7C3AED;',
        ],
        ['fr' => 'Avertissement', 'en' => 'Warning'],
        ['fr' => 'Blâme', 'en' => 'Serious Warning'],
        ['fr' => 'Consigne', 'en' => 'Suspension'],
        ['fr' => 'Exclusion', 'en' => 'Exclusion'],
    ];
@endphp

<div class="work-badges">
    @foreach ($workItems as $workItem)
        @php
            $isCouncilItem = $councilCode && stripos($workItem['fr'], $councilCode) !== false;
            $style = !empty($workItem['active'])
                ? $workItem['activeStyle']
                : ($isCouncilItem ? 'background:#EFF6FF;border-color:#4A86C8;' : '');
        @endphp
        <div class="work-badge" style="{{ $style }}">
            <div class="wbfr">{{ $workItem['fr'] }}</div>
            <div class="wben">{{ $workItem['en'] }}</div>
        </div>
    @endforeach
</div>
