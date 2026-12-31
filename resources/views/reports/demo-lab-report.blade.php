<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Demo Laboratory Report</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; color: #1f2937; margin: 0; }
        h1 { font-size: 17px; margin: 0 0 2px; color: #0f4c81; }
        .muted { color: #6b7280; font-size: 9.5px; }
        .header { border-bottom: 2px solid #0f4c81; padding-bottom: 8px; margin-bottom: 12px; }
        table { width: 100%; border-collapse: collapse; margin-top: 8px; }
        th, td { border: 1px solid #d1d5db; padding: 5px 7px; text-align: left; }
        th { background: #eef4fa; }
        .disclaimer { margin-top: 18px; padding: 8px; border: 1px solid #d97706; background: #fffbeb; font-size: 9px; color: #78350f; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Klinik Demo Laboratory</h1>
        <div class="muted">Fictitious laboratory report for local preview. Not a real medical document.</div>
    </div>

    <table>
        <tr><th>Patient</th><td>{{ $patientName }}</td><th>Report date</th><td>{{ $reportDate }}</td></tr>
        <tr><th>Ordering doctor</th><td>Dr. Lim Wei Ming</td><th>Sample</th><td>Fasting</td></tr>
    </table>

    <table>
        <tr><th>Parameter</th><th>Result</th><th>Reference range</th></tr>
        @foreach($rows as $row)
            <tr><td>{{ $row[0] }}</td><td>{{ $row[1] }}</td><td>{{ $row[2] }}</td></tr>
        @endforeach
    </table>

    <div class="disclaimer">
        DEMO DOCUMENT: All names, dates and results in this file are fictitious and exist only so the document
        preview, download and verification screens can be tried locally. It must not be used for medical decisions.
    </div>
</body>
</html>
