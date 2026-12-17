<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsEvents;
use App\Models\TagTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// 15 Dec 2026 — Setups > Carton Tag Templates (Further Processing PDF §4).
class TagTemplateController extends Controller
{
    use LogsEvents;

    /** Fields a carton tag can show (the apps draw them). */
    public const FIELDS = [
        'logo', 'company', 'carton_id', 'boneless_id', 'product', 'cut_type', 'supplier', 'customer', 'consignee',
        'container', 'slaughter_date', 'processing_date', 'net_weight', 'gross_weight', 'tare_weight', 'destination',
        'department', 'barcode', 'text',
    ];

    public function index()
    {
        return TagTemplate::orderByDesc('is_default')->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $template = DB::transaction(function () use ($data, $request) {
            if (! empty($data['is_default'])) {
                TagTemplate::where('is_default', true)->get()->each->update(['is_default' => false]);
            }

            return TagTemplate::create($data + ['created_by' => $request->user()?->name]);
        });
        $this->logEvent('Setups', 'Carton Tag Template', $template->id, 'Create', "{$template->name} ({$template->width_mm} × {$template->height_mm} mm)");

        return response()->json($template, 201);
    }

    public function update(Request $request, TagTemplate $tagTemplate)
    {
        $data = $this->validated($request);
        DB::transaction(function () use ($data, $tagTemplate) {
            if (! empty($data['is_default'])) {
                TagTemplate::where('is_default', true)->where('id', '!=', $tagTemplate->id)->get()->each->update(['is_default' => false]);
            }
            $tagTemplate->update($data);
        });
        $this->logEvent('Setups', 'Carton Tag Template', $tagTemplate->id, 'Update', "{$tagTemplate->name} ({$tagTemplate->width_mm} × {$tagTemplate->height_mm} mm)");

        return $tagTemplate;
    }

    public function destroy(TagTemplate $tagTemplate)
    {
        $this->logEvent('Setups', 'Carton Tag Template', $tagTemplate->id, 'Delete', $tagTemplate->name);
        $tagTemplate->delete();

        return response()->noContent();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'width_mm' => ['required', 'numeric', 'min:20', 'max:300'],
            'height_mm' => ['required', 'numeric', 'min:15', 'max:300'],
            'copies' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'is_default' => ['sometimes', 'boolean'],
            'elements' => ['required', 'array', 'min:1', 'max:40'],
            'elements.*.key' => ['required', Rule::in(self::FIELDS)],
            'elements.*.x' => ['required', 'numeric', 'min:0', 'max:300'],
            'elements.*.y' => ['required', 'numeric', 'min:0', 'max:300'],
            'elements.*.w' => ['nullable', 'numeric', 'min:1', 'max:300'],
            'elements.*.h' => ['nullable', 'numeric', 'min:1', 'max:300'],
            'elements.*.size' => ['nullable', 'numeric', 'min:4', 'max:72'],
            'elements.*.bold' => ['nullable', 'boolean'],
            'elements.*.label' => ['nullable', 'boolean'],
            'elements.*.text' => ['nullable', 'string', 'max:200'],
        ]);
    }
}
