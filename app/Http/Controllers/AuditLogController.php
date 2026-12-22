<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\FieldOffice;
use App\Models\Member;
use App\Models\MemberRequirement;
use App\Models\Signatory;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AuditLogController extends Controller
{
    private const MODEL_LABELS = [
        Member::class => 'Member',
        MemberRequirement::class => 'Eligibility Requirement',
        Signatory::class => 'Signatory',
        FieldOffice::class => 'Field Office',
        User::class => 'User Account',
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();

        $logs = AuditLog::query()
            ->with('user:id,name')
            // Field-office-scoped staff (Field Director and FO Admin) only see
            // activity within their own Field Office (spec 4.2).
            ->when($user->role->isFieldOfficeScoped(),
                fn ($q) => $q->whereIn('field_office_id', $user->scopedFieldOfficeIds()))
            ->when($request->filled('action'), fn ($q) => $q->where('action', $request->string('action')))
            ->when($request->filled('type'), fn ($q) => $q->where('auditable_type', $request->string('type')))
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'actor' => $log->user?->name ?? 'System',
                'model' => self::MODEL_LABELS[$log->auditable_type] ?? class_basename($log->auditable_type),
                'record_id' => $log->auditable_id,
                'changes' => $log->changes,
                'created_at' => $log->created_at->format('M d, Y H:i'),
            ]);

        return Inertia::render('AuditLogs/Index', [
            'logs' => $logs,
            'filters' => $request->only('action', 'type'),
            'types' => collect(self::MODEL_LABELS)
                ->map(fn ($label, $class) => ['value' => $class, 'label' => $label])
                ->values(),
        ]);
    }
}
