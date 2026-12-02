<?php

namespace App\Http\Controllers;

use App\Models\Gender;
use App\Support\UniqueName;
use Illuminate\Http\Request;

class GenderController extends Controller
{
    public function index()
    {
        return Gender::orderBy('name')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());

        return Gender::create($data);
    }

    public function show(Gender $gender)
    {
        return $gender;
    }

    public function update(Request $request, Gender $gender)
    {
        $data = $request->validate($this->rules($gender->id));
        $gender->update($data);

        return $gender;
    }

    public function destroy(Gender $gender)
    {
        $gender->delete();

        return response()->noContent();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            // Same name twice (any case / spaces) is refused, so a repeated upload adds nothing.
            'name' => ['required', 'string', 'max:255', UniqueName::rule(Gender::class, $ignoreId)],
            'code' => ['nullable', 'string', 'max:50'],
        ];
    }
}
