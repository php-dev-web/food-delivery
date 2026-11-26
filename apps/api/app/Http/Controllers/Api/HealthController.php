<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function readiness(Migrator $migrator): JsonResponse
    {
        try {
            DB::connection()->select('select 1');
            $paths = array_merge($migrator->paths(), [database_path('migrations')]);
            $migrationFiles = $migrator->getMigrationFiles($paths);
            $ranMigrations = $migrator->repositoryExists()
                ? $migrator->getRepository()->getRan()
                : [];
            if (array_diff(array_keys($migrationFiles), $ranMigrations)) {
                return response()->json(['status' => 'unavailable'], 503)
                    ->header('Cache-Control', 'no-store');
            }
        } catch (Throwable) {
            return response()->json(['status' => 'unavailable'], 503)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json(['status' => 'ready'])
            ->header('Cache-Control', 'no-store');
    }
}
