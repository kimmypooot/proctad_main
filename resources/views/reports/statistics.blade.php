<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #222; }
        h1 { font-size: 16px; margin: 0; }
        h2 { font-size: 12px; margin: 18px 0 4px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #bbb; padding: 3px 6px; text-align: left; }
        th { background: #eee; }
    </style>
</head>
<body>
    <h1>PROCTAD Reports &amp; Statistics</h1>
    <p>CSC Regional Office VIII &middot; generated {{ now()->format('F j, Y g:i A') }}<br>{{ $filterSummary }}</p>

    <table>
        <tr><th>Active members</th><th>Service records</th><th>Attendance confirmed</th></tr>
        <tr><td>{{ $summary['active_members'] }}</td><td>{{ $summary['service_records'] }}</td><td>{{ $summary['attended'] }}</td></tr>
    </table>

    @foreach (['By Field Office' => $byFieldOffice, 'By Gender' => $byGender, 'By Exam Type' => $byExamType, 'By Year' => $byYear] as $title => $rows)
        <h2>{{ $title }}</h2>
        <table>
            <tr><th>Name</th><th>Attended</th><th>Total</th></tr>
            @forelse ($rows as $row)
                <tr><td>{{ $row['label'] }}</td><td>{{ $row['attended'] }}</td><td>{{ $row['total'] }}</td></tr>
            @empty
                <tr><td colspan="3">No data for the selected filters.</td></tr>
            @endforelse
        </table>
    @endforeach

    <h2>Training Attendance</h2>
    <table>
        <tr><th>Participants</th><th>Attended</th><th>Rate</th></tr>
        <tr><td>{{ $trainingStats['total_participants'] }}</td><td>{{ $trainingStats['attended'] }}</td><td>{{ $trainingStats['attendance_rate'] !== null ? $trainingStats['attendance_rate'].'%' : '—' }}</td></tr>
    </table>

    <h2>Venue Staffing Readiness</h2>
    <table>
        <tr><th>School</th><th>Examination</th><th>Date</th><th>Rooms staffed</th><th>Readiness</th></tr>
        @forelse ($venueReadiness as $row)
            <tr><td>{{ $row['school'] }}</td><td>{{ $row['examination'] }}</td><td>{{ $row['exam_date'] }}</td><td>{{ $row['staffed_rooms'] }} / {{ $row['total_rooms'] }}</td><td>{{ $row['readiness_percent'] !== null ? $row['readiness_percent'].'%' : 'No rooms' }}</td></tr>
        @empty
            <tr><td colspan="5">No venues for the selected filters.</td></tr>
        @endforelse
    </table>
</body>
</html>
