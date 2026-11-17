<?php

namespace App\Http\Controllers;

use App\Models\MeatChecker;
use App\Support\NextCode;
use App\Support\UniqueName;
use Illuminate\Http\Request;

class MeatCheckerController extends Controller
{
    public function index()
    {
        return MeatChecker::orderBy('meat_checker_code')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $data['name'] = trim($data['name']);
        $data['meat_checker_code'] = NextCode::for(MeatChecker::class, 'meat_checker_code', 'MC');

        return MeatChecker::create($data);
    }

    public function show(MeatChecker $meatChecker)
    {
        return $meatChecker->makeVisible('attachment_file_data');
    }

    // Only the fields sent are changed: an edit without attachment_file_data
    // keeps the stored attachment, and null clears it.
    public function update(Request $request, MeatChecker $meatChecker)
    {
        $data = $request->validate($this->rules($meatChecker->id));
        $data['name'] = trim($data['name']);
        $meatChecker->update($data);

        return $meatChecker;
    }

    public function destroy(MeatChecker $meatChecker)
    {
        $meatChecker->delete();

        return response()->noContent();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255', UniqueName::rule(MeatChecker::class, $ignoreId)],
            'registration_no' => ['nullable', 'string', 'max:255'],
            'shift_allocation' => ['nullable', 'string', 'max:255'],
            'attachment_name' => ['nullable', 'string', 'max:255'],
            'attachment_file_type' => ['nullable', 'string', 'max:255'],
            'attachment_file_data' => ['nullable', 'string'],
            'attachment_title' => ['nullable', 'string', 'max:255'],
            'attachment_description' => ['nullable', 'string'],
        ];
    }
}
