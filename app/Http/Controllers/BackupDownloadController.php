<?php

namespace App\Http\Controllers;

use App\Backups\DownloadBuilder;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a prepared backup download. The URL is signed and expires after
 * 24 hours, and the person must also be signed in as admin or manager:
 * a backup holds the customer's database and wp-config.php.
 */
class BackupDownloadController extends Controller
{
    public function __invoke(Request $request, string $file): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return redirect('/admin/login');
        }

        abort_unless($user->canAdminister(), 403);

        $path = DownloadBuilder::path($file);
        abort_if($path === null, 404);

        return response()->download($path, $file, [
            'Content-Type' => str_ends_with($file, '.zip') ? 'application/zip' : 'application/gzip',
            'Cache-Control' => 'no-store',
        ]);
    }
}
