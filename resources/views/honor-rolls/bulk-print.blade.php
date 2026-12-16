@php
    $isAnglophone = $isAnglophone ?? false;
@endphp
<!DOCTYPE html>
<html lang="{{ $isAnglophone ? 'en' : 'fr' }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $isAnglophone ? 'Honor Rolls' : 'Tableaux d’honneur' }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 4mm 5mm;
        }

        * {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
            padding: 0;
            font-family: "Palatino Linotype", "Book Antiqua", "URW Palladio L", Georgia, serif;
            color: #172033;
            background: #eef2f7;
        }

        .honor-certificate {
            --honor-primary: #1A3A6B;
            --honor-accent: #C8A415;
            --honor-orange: #E87722;
            position: relative;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            width: 198mm;
            height: 139mm;
            margin: 0 auto 4mm;
            padding: 3mm 10mm 6mm;
            overflow: hidden;
            background:
                radial-gradient(ellipse at 8% 12%, rgba(26, 92, 42, 0.16), transparent 42%),
                radial-gradient(ellipse at 92% 88%, rgba(232, 119, 34, 0.16), transparent 44%),
                linear-gradient(135deg, #F0F7F1 0%, #FFF7EF 50%, #F3F8F2 100%);
            text-align: center;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .honor-frame {
            position: absolute;
            inset: 1mm;
            z-index: 0;
            color: var(--honor-accent);
            font-family: Georgia, serif;
            pointer-events: none;
        }

        .honor-frame-corner {
            position: absolute;
            color: var(--honor-accent);
            font-size: 19pt;
            font-weight: 700;
            line-height: 1;
        }

        .honor-frame-corner span,
        .honor-frame-medallion span {
            color: var(--honor-orange);
        }

        .honor-frame-top-left {
            top: 2mm;
            left: 2mm;
        }

        .honor-frame-top-right {
            top: 2mm;
            right: 2mm;
        }

        .honor-frame-bottom-left {
            bottom: 2mm;
            left: 2mm;
        }

        .honor-frame-bottom-right {
            right: 2mm;
            bottom: 2mm;
        }

        .honor-frame-medallion {
            position: absolute;
            color: var(--honor-accent);
            font-size: 15pt;
            font-weight: 700;
            line-height: 1;
            text-align: center;
        }

        .honor-frame-top,
        .honor-frame-bottom {
            left: 50%;
            transform: translateX(-50%);
        }

        .honor-frame-top {
            top: 2mm;
        }

        .honor-frame-bottom {
            bottom: 2mm;
        }

        .honor-frame-left,
        .honor-frame-right {
            top: 50%;
            transform: translateY(-50%);
        }

        .honor-frame-left {
            left: 2mm;
        }

        .honor-frame-right {
            right: 2mm;
        }

        .honor-certificate > header,
        .honor-description,
        .honor-bottom {
            position: relative;
            z-index: 1;
        }

        .honor-certificate:nth-of-type(even) {
            break-after: page;
            page-break-after: always;
        }

        .honor-certificate:last-child {
            break-after: auto;
            page-break-after: auto;
        }

        .honor-logo {
            display: block;
            width: 28mm;
            height: 28mm;
            margin: 0 auto 0;
            margin-top: 1rem;
            object-fit: contain;
        }

        .honor-school-name {
            margin: 0;
            color: #102A4C;
            font-size: 17pt;
            font-weight: 900;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            margin-bottom: 0.3rem;
        }

        .honor-motto {
            margin-top: 0.5mm;
            color: #000;
            font-size: 11pt;
            font-style: italic;
            margin-bottom: 0.7rem;
        }

        .honor-period-label,
        .honor-year-label {
            color: #000;
            font-size: 13pt;
            font-style: italic;
        }

        .honor-period-value,
        .honor-year-value {
            color: #102A4C;
            font-size: 15pt;
            font-weight: 800;
        }

        .honor-period-line {
            display: block;
            margin-bottom: 1.5mm;
        }

        .honor-period-separator {
            margin: 0 1mm;
            color: #000;
            font-size: 13pt;
        }

        .honor-title {
            margin: 0.5mm 0 0;
            color: var(--honor-primary);
            font-size: 25pt;
            font-weight: 900;
            letter-spacing: 0.06em;
            /* margin-bottom: ; */
            margin-top: 0.5rem;
        }

        .honor-description {
            max-width: 170mm;
            margin: 0 auto;
            color: #000;
            font-size: 13pt;
            line-height: 1.4;
        }

        .honor-value {
            color: #102A4C;
            font-size: 15pt;
            font-weight: 800;
        }

        .honor-bottom {
            display: grid;
            grid-template-columns: 1fr 30mm 1fr;
            align-items: end;
            gap: 7mm;
            margin-top: 2mm;
            text-align: left;
        }

        .honor-awards {
            display: grid;
            gap: 2mm;
            padding-bottom: 2mm;
            color: #000;
            font-size: 11pt;
            font-family: "Arial Black", Arial, sans-serif;
            font-style: italic;
            font-weight: 900;
            margin-left: 3rem;
        }

        .honor-award {
            display: flex;
            align-items: center;
            gap: 2mm;
            color: #000;
            font-weight: 800;
        }

        .honor-award > span:not(.honor-check) {
            font-family: "Arial Black", Arial, sans-serif;
            font-weight: 900;
            -webkit-text-stroke: 0.35px #000;
        }

        .honor-check {
            display: inline-flex;
            width: 5.5mm;
            height: 5.5mm;
            align-items: center;
            justify-content: center;
            border: 2px solid #000;
            color: #000;
            font-family: "Arial Black", Arial, sans-serif;
            font-size: 12pt;
            font-weight: 900;
            font-style: normal;
            -webkit-text-stroke: 0.5px #000;
        }

        .honor-student-photo {
            width: 27mm;
            height: 29mm;
            border: 1px solid #C8A415;
            object-fit: cover;
        }

        .honor-signature {
            display: flex;
            min-height: 30mm;
            flex-direction: column;
            align-items: flex-end;
            justify-content: flex-end;
            text-align: center;
            color: #000;
            font-size: 12pt;
            font-weight: 800;
            margin-right: 3rem;
        }

        .honor-seal {
            position: absolute;
            right: 12mm;
            bottom: 8mm;
            z-index: 5;
            display: flex;
            width: 60mm;
            height: 60mm;
            align-items: center;
            justify-content: center;
            opacity: 0.96;
            pointer-events: none;
            transform: rotate(-12deg);
        }

        .honor-seal img {
            max-width: 60mm;
            max-height: 60mm;
            object-fit: contain;
        }

        .honor-seal svg {
            width: 92px;
            height: 48px;
        }

        .honor-principal {
            font-size: 12pt;
            font-weight: 900;
        }

        @media print {
            html,
            body {
                background: #fff;
            }

            .no-print {
                display: none !important;
            }

            .honor-certificate {
                margin: 0 auto 4mm;
                box-shadow: none !important;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }
        }

        @media screen and (max-width: 760px) {
            body {
                padding: 0.5rem;
            }

            .honor-certificate {
                width: 100%;
                height: auto;
                min-height: 0;
                margin: 0 auto 0.75rem;
                padding: 1.5rem 1rem;
            }

            .honor-logo {
                width: 22mm;
                height: 22mm;
                margin-top: 0.5rem;
            }

            .honor-school-name {
                font-size: clamp(14pt, 5vw, 17pt);
                margin-bottom: 0.3rem;
            }

            .honor-title {
                font-size: clamp(17pt, 6vw, 25pt);
                margin-top: 0.35rem;
            }

            .honor-description {
                max-width: 100%;
                margin: 1.25rem auto;
                font-size: 11pt;
                line-height: 1.55;
            }

            .honor-value,
            .honor-year-value {
                font-size: 12pt;
            }

            .honor-bottom {
                grid-template-columns: minmax(0, 1fr) 22mm minmax(0, 1fr);
                gap: 0.5rem;
            }

            .honor-awards {
                margin-left: 0;
                padding-bottom: 0;
                font-size: 10pt;
            }

            .honor-student-photo {
                width: 20mm;
                height: 25mm;
            }

            .honor-signature {
                min-height: 20mm;
                margin-right: 0;
                align-items: center;
                font-size: 10pt;
            }

            .honor-principal {
                font-size: 10pt;
            }

            .honor-seal {
                right: 4mm;
                bottom: 2mm;
                width: 44mm;
                height: 44mm;
            }

            .honor-seal img {
                max-width: 44mm;
                max-height: 44mm;
            }

            .honor-frame-corner {
                font-size: 14pt;
            }

            .honor-frame-medallion {
                font-size: 11pt;
            }

            .honor-frame-left,
            .honor-frame-right {
                display: none;
            }
        }
    </style>
</head>
<body>
    @include('students.documents.partials.print-toolbar', ['isAnglophone' => $isAnglophone])

    @isset($certificates)
        @if($certificates->isEmpty())
            <p style="margin:20mm auto;text-align:center;color:#111;font-size:14pt;font-weight:700;">
                {{ $emptyMessage ?? ($isAnglophone ? 'No students are eligible for the honor roll during this period.' : 'Aucun élève n’est éligible au tableau d’honneur pour cette période.') }}
            </p>
        @else
            @foreach($certificates as $certificate)
                @include('honor-rolls.partials.certificate', $certificate)
            @endforeach
        @endif
    @else
        <!-- bulk-document-pages -->
    @endisset
</body>
</html>
