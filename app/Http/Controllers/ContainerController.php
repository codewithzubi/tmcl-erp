<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 20 Oct feedback, point 12 — containers are only ever created as a series
// (generate); a container can be deleted only while nothing has been
// transferred into it. 15 Dec 2026 — a planned (target) weight, and the
// status (Pending / Processing / Exported) follows the meat unless an
// authorised user sets it by hand.
class ContainerController extends Controller
{
    use LogsEvents;

    public function index()
    {
        return Container::orderByDesc('container_date')->orderBy('vendor')->orderBy('serial')->get();
    }

    public function generate(Request $request)
    {
        $data = $request->validate([
            'vendor' => ['required', 'string', 'max:100', 'regex:/^[^\/]+$/'],
            'container_date' => ['required', 'date'],
            'count' => ['required', 'integer', 'min:1', 'max:200'],
            'start_serial' => ['required', 'integer', 'min:1'],
            'planned_weight' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $vendor = strtoupper(trim($data['vendor']));
        $date = Carbon::parse($data['container_date'])->startOfDay();
        $rows = [];
        for ($i = 0; $i < $data['count']; $i++) {
            $serial = $data['start_serial'] + $i;
            $rows[] = [
                'name' => "Container-{$vendor}-{$date->format('j M Y')}-{$serial}",
                'vendor' => $vendor,
                'container_date' => $date->toDateString(),
                'serial' => $serial,
                'planned_weight' => $data['planned_weight'] ?? null,
            ];
        }

        $existing = Container::whereIn('name', array_column($rows, 'name'))->pluck('name');
        if ($existing->isNotEmpty()) {
            throw ValidationException::withMessages([
                'start_serial' => 'Already exists: ' . $existing->implode(', '),
            ]);
        }

        $created = DB::transaction(fn () => collect($rows)->map(fn ($row) => Container::create($row)));

        $first = $created->first();
        $last = $created->last();
        $this->logEvent('Container Management', 'Containers', $first->id, 'Create',
            $created->count() > 1 ? "{$first->name} to {$last->name}" : $first->name);

        return response()->json($created, 201);
    }

    public function update(Request $request, Container $container)
    {
        // status: a status set by hand, or null/"" = Automatic.
        $data = $request->validate([
            'planned_weight' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'status' => ['sometimes', 'nullable', Rule::in(Container::STATUSES)],
        ]);

        $changes = [];
        if (array_key_exists('planned_weight', $data)) {
            $changes['planned_weight'] = $data['planned_weight'];
        }
        if (array_key_exists('status', $data)) {
            $changes['status'] = $data['status'] ?: null;
            $changes['closed_at'] = $changes['status'] === 'Exported' ? ($container->closed_at ?? now()) : null;
        }
        $old = ['planned_weight' => $container->planned_weight, 'status' => $container->status];
        $container->update($changes);

        $parts = [];
        if ($container->wasChanged('planned_weight')) {
            $fmt = fn ($v) => $v === null ? 'none' : number_format((float) $v, 2).' kg';
            $parts[] = 'Planned weight '.$fmt($old['planned_weight']).' → '.$fmt($container->planned_weight);
        }
        if ($container->wasChanged('status')) {
            $parts[] = 'Status '.($old['status'] ?: 'Automatic').' → '.($container->status ?: 'Automatic');
        }
        if ($parts !== []) {
            $this->logEvent('Container Management', 'Containers', $container->id, 'Update', $container->name.': '.implode('; ', $parts));
        }

        return $container;
    }

    public function destroy(Container $container)
    {
        if ($container->meatTransferEntries()->exists()) {
            abort(409, 'This container already has meat in it and cannot be deleted.');
        }

        $this->logEvent('Container Management', 'Containers', $container->id, 'Delete', $container->name);
        $container->delete();

        return response()->noContent();
    }
}
