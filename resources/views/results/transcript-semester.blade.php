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
    <h1>Semester Result — {{ $student->user->first_name }} {{ $student->user->last_name }}</h1>
    <p>Matric Number: {{ $student->matric_number }}<br>
       Program: {{ $student->program->name }}<br>
       Semester: {{ $row->semester->name }}</p>

    <table>
        <thead>
            <tr><th>Course</th><th>Title</th><th>Credit Units</th><th>Total Score</th><th>Grade</th><th>Grade Point</th></tr>
        </thead>
        <tbody>
        @foreach ($grades as $grade)
            <tr>
                <td>{{ $grade->course->code }}</td>
                <td>{{ $grade->course->title }}</td>
                <td>{{ $grade->course->credit_units }}</td>
                <td>{{ $grade->total_score }}</td>
                <td>{{ $grade->gradeScale?->grade }}</td>
                <td>{{ $grade->grade_point }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <div class="summary">
        <p><strong>GPA this semester:</strong> {{ $row->gpa }}<br>
           <strong>CGPA:</strong> {{ $row->cgpa }}<br>
           <strong>Total credit units (cumulative):</strong> {{ $row->total_credit_units }}</p>
    </div>
</body>
</html>
