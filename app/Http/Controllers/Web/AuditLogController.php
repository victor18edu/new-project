<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\CrmResources;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    private const EVENT_LABELS = [
        'created' => 'Criado',
        'updated' => 'Atualizado',
        'deleted' => 'Removido',
        'status_changed' => 'Status alterado',
        'note_added' => 'Nota adicionada',
    ];

    private const PER_PAGE = 25;

    public function index(Request $request): View
    {
        Gate::authorize('view-audit-logs');

        $filters = [
            'user_id' => $this->queryString($request, 'user_id'),
            'event' => $this->queryString($request, 'event'),
            'auditable_type' => $this->queryString($request, 'auditable_type'),
            'from' => $this->queryString($request, 'from'),
            'to' => $this->queryString($request, 'to'),
        ];

        $models = AuditLog::query()
            ->select('auditable_type')
            ->distinct()
            ->orderBy('auditable_type')
            ->pluck('auditable_type')
            ->mapWithKeys(fn (string $type): array => [$type => $this->modelLabel($type)])
            ->all();

        $from = $this->parseDate($filters['from']);
        $to = $this->parseDate($filters['to']);

        $logs = AuditLog::query()
            ->with('user')
            ->when(ctype_digit($filters['user_id']), fn ($query) => $query->where('user_id', (int) $filters['user_id']))
            ->when(array_key_exists($filters['event'], self::EVENT_LABELS), fn ($query) => $query->where('event', $filters['event']))
            ->when(array_key_exists($filters['auditable_type'], $models), fn ($query) => $query->where('auditable_type', $filters['auditable_type']))
            ->when($from !== null, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to !== null, fn ($query) => $query->whereDate('created_at', '<=', $to))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('audit-logs.index', [
            'logs' => $logs,
            'filters' => $filters,
            'users' => User::withTrashed()->orderBy('name')->pluck('name', 'id'),
            'events' => self::EVENT_LABELS,
            'models' => $models,
        ]);
    }

    public function show(AuditLog $auditLog): View
    {
        Gate::authorize('view-audit-logs');

        return view('audit-logs.show', [
            'log' => $auditLog->loadMissing('user'),
            'eventLabel' => self::EVENT_LABELS[$auditLog->event] ?? $auditLog->event,
            'modelLabel' => $this->modelLabel($auditLog->auditable_type),
            'oldValues' => AuditLog::filterSensitiveValues($auditLog->old_values ?? []),
            'newValues' => AuditLog::filterSensitiveValues($auditLog->new_values ?? []),
        ]);
    }

    private function modelLabel(string $type): string
    {
        static $labels = null;

        if ($labels === null) {
            $labels = [User::class => 'Usuários'];

            foreach (CrmResources::all() as $definition) {
                $labels[$definition->modelClass] = $definition->label;
            }
        }

        return $labels[$type] ?? class_basename($type);
    }

    private function queryString(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? $value : '';
    }

    private function parseDate(string $value): ?Carbon
    {
        if (trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
