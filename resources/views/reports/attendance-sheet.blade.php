<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Attendance Sheet — {{ $examination->title }}</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 1.5cm; font-size: 12px; }
        h1 { font-size: 16px; margin: 0; text-align: center; }
        h2 { font-size: 13px; margin: 4px 0 12px; text-align: center; font-weight: normal; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #444; padding: 4px 6px; text-align: left; }
        td { height: 26px; }
        section + section { break-before: page; }
        .sign { width: 22%; }
        @media print { button { display: none; } body { margin: 0; } }
    </style>
</head>
<body>
    <button onclick="window.print()">Print</button>

    @forelse ($venues as $venue => $assignments)
        <section>
            <h1>ATTENDANCE SHEET</h1>
            <h2>{{ $examination->title }} &middot; {{ $examination->exam_date->format('F j, Y') }}<br>{{ $venue }}</h2>
            <table>
                <thead>
                    <tr><th>#</th><th>Name</th><th>PROCTAD ID</th><th>Designation</th><th>Room</th><th>Time In</th><th class="sign">Signature</th></tr>
                </thead>
                <tbody>
                    @foreach ($assignments as $assignment)
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>{{ $assignment->member?->name }}</td>
                            <td>{{ $assignment->member?->proctad_id }}</td>
                            <td>{{ $assignment->role->label() }}</td>
                            <td>{{ $assignment->room?->room_number }}</td>
                            <td>{{ $assignment->attendance_confirmed_at?->format('g:i A') }}</td>
                            <td></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @empty
        <p>No one is assigned to this examination yet.</p>
    @endforelse
</body>
</html>
