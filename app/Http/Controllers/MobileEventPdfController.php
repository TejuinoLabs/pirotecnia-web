<?php

namespace App\Http\Controllers;

use App\Services\Events\MobileEventPdfLink;
use Illuminate\Http\Request;

class MobileEventPdfController extends Controller
{
    public function __invoke(Request $request, string $token, MobileEventPdfLink $links)
    {
        return $links->response($token, $request->boolean('download'));
    }
}
