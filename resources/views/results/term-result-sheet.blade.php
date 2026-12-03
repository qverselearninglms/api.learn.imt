<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: sans-serif; font-size: 12px; }
        h1 { font-size: 16px; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #999; padding: 6px 8px; text-align: left; }
        th { background: #f0f0f0; }
        .summary { margin-top: 16px; }
    </style>
</head>
<body>
    <h1>Term Result Sheet — {{ $student->user->first_name }} {{ $student->user->last_name }}</h1>
    <p>Program: {{ $student->program->name }}<br>
       Term: {{ $row->semester->name }}</p>

    <table>
        <thead>
            <tr><th>Subject</th><th>Title</th><th>Score</th><th>Grade</th></tr>
        </thead>
        <tbody>
        @foreach ($grades as $grade)
            <tr>
                <td>{{ $grade->course->code }}</td>
                <td>{{ $grade->course->title }}</td>
                <td>{{ $grade->total_score }}</td>
                <td>{{ $grade->gradeScale?->grade }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="summary">
        <p><strong>Term Average:</strong> {{ $row->average_score }}<br>
           <strong>Position in Class:</strong> {{ $row->position_in_class ?? 'N/A' }} of {{ $row->total_students_in_class ?? 'N/A' }}<br>
           <strong>Cumulative Average:</strong> {{ $row->cumulative_average ?? 'N/A' }}</p>
    </div>
</body>
</html>
