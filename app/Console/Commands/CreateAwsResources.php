<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

class CreateAwsResources extends Command
{
    protected $signature = 'aws:create-resources';

    protected $description = 'Create the SQS queue and the S3 bucket in Floci';

    public function handle(): int
    {
        if (! app()->environment('local') || ! config('queue.connections.sqs.endpoint')) {
            $this->error('This command is only for Floci on the laptop.');

            return self::FAILURE;
        }

        $queue = config('queue.connections.sqs.queue');
        $bucket = config('filesystems.disks.s3.bucket');

        // Longer than the 30 seconds a job can take, so a running job is not delivered again
        Queue::connection('sqs')->getSqs()->createQueue([
            'QueueName' => $queue,
            'Attributes' => ['VisibilityTimeout' => '60'],
        ]);

        $s3 = Storage::disk('s3')->getClient();

        if (! $s3->doesBucketExistV2($bucket)) {
            $s3->createBucket(['Bucket' => $bucket]);
        }

        $this->info("Queue {$queue} and bucket {$bucket} are ready.");

        return self::SUCCESS;
    }
}
