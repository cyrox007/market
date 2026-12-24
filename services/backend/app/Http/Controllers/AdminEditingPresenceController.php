<?php

namespace App\Http\Controllers;

use Filament\Facades\Filament;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminEditingPresenceController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $panel = Filament::getPanel('admin_sv');
        $user = $request->user('web');
        abort_unless($user && $user->canAccessPanel($panel), 403);
        Filament::setCurrentPanel($panel);

        $data = $request->validate([
            'actor_id' => 'required|string|max:100',
            'window_id' => 'required|uuid',
            'targets' => 'present|array|max:30',
            'targets.*.resource' => 'required|string|max:150',
            'targets.*.record' => 'required|string|max:150',
            'editing' => 'nullable|array|max:5',
            'editing.*.resource' => 'required|string|max:150',
            'editing.*.record' => 'required|string|max:150',
            'page' => 'sometimes|nullable|array',
            'page.kind' => 'required_with:page|in:dashboard,resource,page,other',
            'page.resource' => 'nullable|string|max:150',
            'page.action' => 'nullable|in:index,create,view,edit',
            'page.record' => 'nullable|string|max:150',
            'page.slug' => 'nullable|string|max:150',
        ]);
        abort_unless((string) $user->id === $data['actor_id'], 409);

        $resources = [];
        foreach ($panel->getResources() as $class) {
            $resources[$class::getSlug()] = $class;
        }

        $visible = [];
        $editing = [];
        $records = [];
        $requested = array_merge($data['targets'], $data['editing'] ?? []);
        $rawPage = $data['page'] ?? null;
        if (($rawPage['kind'] ?? null) === 'resource' && in_array($rawPage['action'] ?? null, ['view', 'edit'], true)
            && filled($rawPage['record'] ?? null)) {
            $requested[] = ['resource' => $rawPage['resource'] ?? '', 'record' => $rawPage['record']];
        }
        foreach (collect($requested)->groupBy('resource') as $slug => $targets) {
            $class = $resources[$slug] ?? null;
            abort_unless($class, 422);
            $found = $class::getEloquentQuery()->whereKey($targets->pluck('record')->unique()->all())->get()->keyBy(fn ($record) => (string) $record->getKey());
            foreach ($targets as $target) {
                $record = $found->get($target['record']);
                abort_unless($record, 403);
                $key = $slug.':'.$target['record'];
                $records[$key] = $record;
            }
        }
        foreach (['targets', 'editing'] as $kind) {
            foreach ($data[$kind] ?? [] as $target) {
                $class = $resources[$target['resource']];
                $key = $target['resource'].':'.$target['record'];
                $record = $records[$key];
                abort_unless($kind === 'editing' ? $class::canEdit($record) : $class::canView($record), 403);
                $visible[$key] = $target;
                if ($kind === 'editing') {
                    $editing[$key] = $target;
                }
            }
        }
        $page = $this->authorizedPage($rawPage, $panel, $resources, $records);
        if (($page['record_key'] ?? null) !== null) {
            $target = ['resource' => $page['resource_slug'], 'record' => $page['record_key']];
            $key = $target['resource'].':'.$target['record'];
            $visible[$key] = $target;
            if ($page['page_action'] === 'edit') {
                $editing[$key] = $target;
            }
        }

        DB::transaction(function () use ($data, $editing, $page, $user): void {
            $expires = now()->addSeconds(90);
            DB::table('admin_editing_presence')->where('expires_at', '<=', now())->delete();
            DB::table('admin_panel_presence')->where('expires_at', '<=', now())->delete();

            DB::table('admin_editing_presence')
                ->where('user_id', $user->id)
                ->where('window_id', $data['window_id'])->delete();

            foreach ($editing as $target) {
                DB::table('admin_editing_presence')->insert([
                    'user_id' => $user->id,
                    'window_id' => $data['window_id'],
                    'resource' => $target['resource'],
                    'record_key' => $target['record'],
                    'expires_at' => $expires,
                ]);
            }

            DB::table('admin_panel_presence')
                ->where('user_id', $user->id)
                ->where('window_id', $data['window_id'])->delete();

            if ($page !== null) {
                DB::table('admin_panel_presence')->insert([
                    'user_id' => $user->id,
                    'window_id' => $data['window_id'],
                    ...$page,
                    'last_seen_at' => now(),
                    'expires_at' => $expires,
                ]);
            }
        });

        // A bounded batch of records and peers, independent of the number of table rows.
        $presence = [];
        $result = [];
        foreach ($visible as $key => $target) {
            $presence[$key] = ['view' => [], 'edit' => []];
            $result[$key] = [];
        }
        if ($visible !== []) {
            $pairs = collect($visible)->groupBy('resource');
            $filter = function ($query, string $resourceColumn) use ($pairs): void {
                $query->where(function ($query) use ($pairs, $resourceColumn): void {
                    foreach ($pairs as $slug => $targets) {
                        $query->orWhere(fn ($q) => $q->where($resourceColumn, $slug)->whereIn('record_key', $targets->pluck('record')->all()));
                    }
                });
            };
            $edits = DB::table('admin_editing_presence')->where('expires_at', '>', now())->where('user_id', '!=', $user->id);
            $filter($edits, 'resource');
            $views = DB::table('admin_panel_presence')->where('expires_at', '>', now())->where('user_id', '!=', $user->id)
                ->where('page_kind', 'resource')->whereIn('page_action', ['view', 'edit']);
            $filter($views, 'resource_slug');
            $rows = $views->select('user_id', 'resource_slug as resource', 'record_key', 'page_action as action')
                ->unionAll($edits->select('user_id', 'resource', 'record_key')->selectRaw("'edit' as action"))->get();
            $peers = User::query()->with(['roles.permissions', 'permissions'])->whereKey($rows->pluck('user_id')->unique()->all())->get()->keyBy('id');
            $byRecord = [];
            foreach ($rows as $row) {
                $key = $row->resource.':'.$row->record_key;
                $peer = $peers->get($row->user_id);
                if (! $peer || ! $peer->canAccessPanel($panel)
                    || ! Gate::forUser($peer)->allows($row->action === 'edit' ? 'update' : 'view', $records[$key])) {
                    continue;
                }
                $old = $byRecord[$key][$peer->id]['action'] ?? null;
                if ($old !== 'edit') {
                    $byRecord[$key][$peer->id] = ['action' => $row->action, 'name' => $peer->name];
                }
            }
            foreach ($byRecord as $key => $people) {
                ksort($people);
                foreach ($people as $person) {
                    $presence[$key][$person['action']][] = $person['name'];
                }
                $result[$key] = $presence[$key]['edit'];
            }
        }

        return response()->json(['records' => $result, 'presence' => $presence, 'ttl' => 90])
            ->header('Cache-Control', 'no-store, private');
    }

    /** @return array<string, string|null>|null */
    private function authorizedPage(?array $page, $panel, array $resources, array $records): ?array
    {
        if ($page === null) {
            return null;
        }

        $kind = $page['kind'] ?? null;
        $details = [
            'page_kind' => $kind,
            'resource_slug' => null,
            'page_action' => null,
            'record_key' => null,
            'page_slug' => null,
        ];

        if ($kind === 'dashboard' || $kind === 'other') {
            return $details;
        }

        if ($kind === 'page') {
            $pages = [];
            foreach ($panel->getPages() as $class) {
                $pages[$class::getSlug()] = $class;
            }
            $class = $pages[$page['slug'] ?? ''] ?? null;
            abort_unless($class, 422);
            abort_unless($class::canAccess(), 403);

            return [...$details, 'page_slug' => $page['slug']];
        }

        abort_unless($kind === 'resource', 422);
        $class = $resources[$page['resource'] ?? ''] ?? null;
        $action = $page['action'] ?? null;
        abort_unless($class && in_array($action, ['index', 'create', 'view', 'edit'], true), 422);
        abort_unless(array_key_exists($action, $class::getPages()), 422);

        $recordKey = null;
        if (in_array($action, ['edit', 'view'], true)) {
            $recordKey = $page['record'] ?? null;
            abort_unless(filled($recordKey), 422);
            $record = $records[$page['resource'].':'.$recordKey] ?? null;
            abort_unless($record && ($action === 'edit'
                ? $class::canEdit($record)
                : $class::canView($record)), 403);
        } else {
            abort_unless(! filled($page['record'] ?? null), 422);
            abort_unless($action === 'create' ? $class::canCreate() : $class::canViewAny(), 403);
        }

        return [
            ...$details,
            'resource_slug' => $page['resource'],
            'page_action' => $action,
            'record_key' => $recordKey,
        ];
    }

    public function release(Request $request): JsonResponse
    {
        abort_unless($request->user('web')?->canAccessPanel(Filament::getPanel('admin_sv')), 403);
        $data = $request->validate([
            'actor_id' => 'required|string|max:100',
            'window_id' => 'required|uuid',
        ]);
        abort_unless((string) $request->user('web')->id === $data['actor_id'], 409);

        DB::table('admin_editing_presence')
            ->where('user_id', $request->user('web')->id)
            ->where('window_id', $data['window_id'])->delete();
        DB::table('admin_panel_presence')
            ->where('user_id', $request->user('web')->id)
            ->where('window_id', $data['window_id'])->delete();

        return response()->json(['released' => true])
            ->header('Cache-Control', 'no-store, private');
    }
}
