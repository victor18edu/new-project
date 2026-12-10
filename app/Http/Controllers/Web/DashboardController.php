<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsAppAttendance;
use App\Support\CrmResources;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class DashboardController extends Controller
{
    private const COUNTS_CACHE_KEY = 'crm:dashboard:counts';

    private const COUNTS_CACHE_SECONDS = 60;

    public function __invoke(): View
    {
        // Os contadores mudam pouco e antes custavam um COUNT por recurso.
        $counts = Cache::remember(
            self::COUNTS_CACHE_KEY,
            self::COUNTS_CACHE_SECONDS,
            fn (): array => $this->counts(),
        );

        $groups = [];

        $groups['Geral'] = [[
            'label' => 'Usuários',
            'description' => 'Gerencie usuários e permissões de acesso.',
            'route' => route('web.users.index'),
            'count' => $counts['users'] ?? 0,
        ]];

        foreach (CrmResources::grouped() as $group => $definitions) {
            foreach ($definitions as $definition) {
                $groups[$group][] = [
                    'label' => $definition->label,
                    'description' => 'Cadastre e gerencie '.mb_strtolower($definition->label).'.',
                    'route' => route($definition->indexRoute()),
                    'count' => $counts[$definition->key] ?? 0,
                ];
            }
        }

        $pendingHumanAttendances = WhatsAppAttendance::query()
            ->with(['contact:id,name,whatsapp', 'instance:id,name,label'])
            ->pendingHuman()
            ->latest('id')
            ->limit(10)
            ->get();

        return view('dashboard', [
            'groups' => $groups,
            'pendingHumanAttendances' => $pendingHumanAttendances,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = ['users' => User::count()];

        foreach (CrmResources::all() as $key => $definition) {
            $counts[$key] = $definition->modelClass::count();
        }

        return $counts;
    }
}
