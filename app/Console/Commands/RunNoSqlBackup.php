<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\Process\Process;
use Throwable;

class RunNoSqlBackup extends Command
{
    protected $signature = 'nosql:backup-work';
    protected $description = 'Run the queued local demo MongoDB backup';

    public function handle(): int
    {
        $db = DB::connection('mongodb')->getDatabase();
        if (! app()->isLocal() || $db->getDatabaseName() !== 'shop_hoatuoi_nosql_demo') {
            return self::FAILURE;
        }
        $queue = $db->nosql_backup_requests;
        $lease = now()->addMinutes(5);
        $token = (string) Str::uuid();
        $claimed = $queue->findOneAndUpdate(['_id' => 'mongo-demo', '$or' => [
            ['state' => 'queued'],
            ['state' => 'running', 'lease' => ['$lte' => new UTCDateTime]],
        ]], ['$set' => ['state' => 'running', 'lease' => new UTCDateTime($lease), 'token' => $token]]);
        if (! $claimed) {
            return self::SUCCESS;
        }

        $project = (string) config('nosql.compose_project');
        if (! preg_match('/^flower-nosql(?:-[a-z0-9]+)*$/D', $project)) {
            return self::FAILURE;
        }

        $container = $project.'-mongo-1';
        $name = 'mongo-demo-'.$token.'.gz';
        $disk = Storage::disk('local');
        $disk->makeDirectory('nosql-backups');
        $destination = $disk->path('nosql-backups/'.$name);
        try {
            (new Process(['docker','exec',$container,'mongodump','--port','27018',
                '--db','shop_hoatuoi_nosql_demo','--gzip','--archive=/tmp/'.$name]))->setTimeout(90)->mustRun();
            (new Process(['docker','cp',$container.':/tmp/'.$name,$destination]))->setTimeout(60)->mustRun();
            $summary = ['state' => 'complete', 'file' => $name, 'bytes' => filesize($destination)];
        } catch (Throwable $error) {
            logger()->warning('Demo backup failed', ['type' => $error::class]);
            $summary = ['state' => 'failed', 'file' => null, 'bytes' => null];
        }
        $queue->updateOne(['_id' => 'mongo-demo', 'token' => $token], [
            '$set' => $summary + ['finished_at' => new UTCDateTime],
            '$unset' => ['lease' => 1, 'token' => 1],
        ]);

        return $summary['state'] === 'complete' ? self::SUCCESS : self::FAILURE;
    }
}
