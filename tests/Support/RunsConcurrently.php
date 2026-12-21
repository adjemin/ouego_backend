<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/**
 * Lance des actions en même temps, chacune dans son processus et sur sa propre connexion.
 * La classe de test déclare `protected $connectionsToTransact = [];` : ses données doivent être validées pour être
 * vues des autres processus. La base est donc recréée pour le test suivant.
 */
trait RunsConcurrently
{
    /** @return list<string> ce que renvoie chaque action, ou « classe: message » si elle lève une exception */
    protected function race(callable ...$jobs): array
    {
        $files = [];
        $children = [];
        $startAt = microtime(true) + 0.3;
        // Aucun processus n'hérite d'une connexion ouverte
        DB::purge();

        foreach ($jobs as $job) {
            $files[] = $file = tempnam(sys_get_temp_dir(), 'race');
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::connection()->getPdo();
                    usleep((int) max(0, ($startAt - microtime(true)) * 1000000));
                    $result = (string) $job();
                } catch (\Throwable $e) {
                    $result = $e::class.': '.$e->getMessage();
                }
                file_put_contents($file, $result);
                // Sans passer par la fin de PHPUnit
                posix_kill(getmypid(), SIGKILL);
            }
            $children[] = $pid;
        }

        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        return array_map(function (string $file) {
            $result = file_get_contents($file);
            unlink($file);

            return $result;
        }, $files);
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }
}
