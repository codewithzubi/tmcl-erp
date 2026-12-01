<?php

namespace App\Http\Controllers;

use App\Support\DataVersion;
use Illuminate\Http\JsonResponse;

class DataVersionController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['version' => DataVersion::current()]);
    }
}
