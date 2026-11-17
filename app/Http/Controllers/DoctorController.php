<?php

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Support\NextCode;
use App\Support\UniqueName;
use Illuminate\Http\Request;

class DoctorController extends Controller
{
    public function index()
    {
        return Doctor::orderBy('doctor_code')->get();
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules());
        $data['name'] = trim($data['name']);
        $data['doctor_code'] = NextCode::for(Doctor::class, 'doctor_code', 'DOC');

        return Doctor::create($data);
    }

    public function show(Doctor $doctor)
    {
        return $doctor->makeVisible('attachment_file_data');
    }

    // Only the fields sent are changed: an edit without attachment_file_data
    // keeps the stored attachment, and null clears it.
    public function update(Request $request, Doctor $doctor)
    {
        $data = $request->validate($this->rules($doctor->id));
        $data['name'] = trim($data['name']);
        $doctor->update($data);

        return $doctor;
    }

    public function destroy(Doctor $doctor)
    {
        $doctor->delete();

        return response()->noContent();
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255', UniqueName::rule(Doctor::class, $ignoreId)],
            'registration_no' => ['nullable', 'string', 'max:255'],
            'phone_no' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string'],
            'shift_allocation' => ['nullable', 'string', 'max:255'],
            'attachment_name' => ['nullable', 'string', 'max:255'],
            'attachment_file_type' => ['nullable', 'string', 'max:255'],
            'attachment_file_data' => ['nullable', 'string'],
            'attachment_title' => ['nullable', 'string', 'max:255'],
            'attachment_description' => ['nullable', 'string'],
        ];
    }
}
