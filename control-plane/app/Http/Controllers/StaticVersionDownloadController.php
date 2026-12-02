<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lib\Sites\StaticVersions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a saved static version to the server deploying it, at a signed address that lasts
 * five minutes (the signed middleware refuses anything else). The server checks the file against
 * the SHA-256 it was told, so a changed file fails the deploy rather than being served.
 */
final class StaticVersionDownloadController extends Controller
{
    public function show(StaticVersions $versions, int $version): Response
    {
        $row = DB::table('site_versions')->where('id', $version)->first();
        $file = $row !== null ? $versions->localFile($row) : null;
        if ($file === null) {
            return response()->json(['error' => 'not found'], 404);
        }

        return new BinaryFileResponse($file);
    }
}
