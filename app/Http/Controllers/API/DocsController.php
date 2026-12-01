<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;

class DocsController extends Controller
{
    /**
     * Halaman Swagger UI.
     */
    public function index()
    {
        return view('api-docs');
    }

    /**
     * Spesifikasi OpenAPI (resources/docs/swagger.json).
     *
     * Disajikan lewat route, bukan file statis di public/, supaya tetap jalan
     * di hosting yang web root-nya terpisah dari folder project.
     */
    public function spec()
    {
        return response()->file(resource_path('docs/swagger.json'), [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
