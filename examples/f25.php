<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowCheckpoint, WorkflowPlan, WorkflowRunner};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use FFMpeg\Storage\{AssetManifest, AssetPublisher, MultipartUploader, ObjectRange, ObjectReader, ObjectTarget,
    PublicationCheckpoint, S3ObjectStorage, TransferControl, UploadCheckpoint, UploadCleanup, UploadException, UploadOptions};

require dirname(__DIR__).'/vendor/autoload.php';

if ($argc !== 5) {
    fwrite(STDERR, "Usage: php examples/f25.php ACTION PRIVATE_DIR JOB PATH_OR_KEY\n");
    exit(2);
}
[, $action, $directory, $job, $value] = $argv;
$key = (string) getenv('F25_CHECKPOINT_KEY');

try {
    if (in_array($action, ['encode', 'encode-resume'], true)) {
        $output = HlsOutput::create(ContainerPath::from($directory.'/published'))
            ->rendition(Rendition::create(RenditionId::named('low'), 640, 360, 700000))
            ->rendition(Rendition::create(RenditionId::named('mid'), 960, 540, 1500000))
            ->rendition(Rendition::create(RenditionId::named('high'), 1280, 720, 3000000));
        $plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($value))->output($output);
        $checkpoint = new WorkflowCheckpoint($directory, $job, $key);
        (new WorkflowRunner())->executeResumable($plan, $checkpoint, resume: $action === 'encode-resume');
        echo $checkpoint->status()['status'], PHP_EOL;
        exit;
    }

    $checkpoint = new UploadCheckpoint($directory, $job, $key);
    if ($action === 'status') {
        $state = $checkpoint->status();
        echo json_encode(['state' => $state->state(), 'confirmedParts' => $state->confirmedParts(),
            'verified' => $state->verifiedObject()], JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }

    $sdk = getenv('F25_SDK_AUTOLOAD');
    if (is_string($sdk)) require_once $sdk;
    if (!class_exists(S3Client::class)) throw new RuntimeException('Install the optional AWS SDK for remote actions.');
    $endpoint = (string) getenv('F25_TEST_ENDPOINT');
    $access = (string) getenv('F25_TEST_ACCESS');
    $secret = (string) getenv('F25_TEST_SECRET');
    $scope = (string) getenv('F25_TEST_SCOPE');
    $bucket = (string) getenv('F25_TEST_BUCKET');
    if (!preg_match('~\Ahttp://127\.0\.0\.1:[0-9]{1,5}\z~', $endpoint) || $access === '' || $secret === ''
        || !str_starts_with($bucket, 'f25-') || getenv('F25_QUALIFIED_CONDITIONS') !== '1') {
        throw new RuntimeException('Configure a qualified loopback test bucket with explicit temporary credentials.');
    }
    $client = new S3Client(['region' => 'us-east-1', 'version' => 'latest', 'endpoint' => $endpoint,
        'use_path_style_endpoint' => true, 'credentials' => ['key' => $access, 'secret' => $secret],
        'retries' => 0, 'http' => ['proxy' => '', 'allow_redirects' => false]]);
    $storage = new S3ObjectStorage($client, $scope, conditionalWrites: true, requestTimeout: 30,
        stableRanges: getenv('F25_QUALIFIED_RANGES') === '1', conditionalPublication: getenv('F25_QUALIFIED_CAS') === '1',
        strictMultipart: getenv('F25_QUALIFIED_MULTIPART') === '1');
    $control = new TransferControl(signal: static function () use ($directory): ?string {
        clearstatcache();
        if (is_file($directory.'/cancel')) return 'cancelled';
        return is_file($directory.'/pause') ? 'paused' : null;
    }, seconds: 180, observe: static function (array $event): void {
        fwrite(STDERR, json_encode(array_intersect_key($event, array_flip(['scope', 'stage', 'percent', 'etaSeconds'])), JSON_THROW_ON_ERROR)."\n");
    }, stageSeconds: ['verify' => 90, 'publish_commit' => 30]);

    if (in_array($action, ['publish', 'sessions'], true)) {
        $publisher = new AssetPublisher($storage, $bucket);
        $asset = 'demo';
        $journal = new PublicationCheckpoint($directory, $job, $key);
        $manifest = AssetManifest::restore(AssetManifest::fromWorkflow($directory.'/published',
            new WorkflowCheckpoint($directory, 'media', $key), $asset, $value)->seal($key), $key);
        if ($action === 'publish') {
            echo json_encode($publisher->publish($manifest, $journal, $control), JSON_THROW_ON_ERROR), PHP_EOL;
            exit;
        }
        $old = $publisher->open($asset, $control);
        if ($old->version() !== getenv('F25_EXPECT_OLD_VERSION') || $old->version() === $value) {
            throw new RuntimeException('Set the expected old version before demonstrating rollback.');
        }
        $published = $publisher->publish($manifest, $journal, $control);
        if ($published['status'] !== 'published') throw new RuntimeException('New version not current; inspect the existing journal.');
        $digest = hash_init('sha256');
        $old->read($old->entry(), static function ($chunk) use ($digest): void { hash_update($digest, $chunk); }, $control);
        $rollback = $publisher->rollback($old, new PublicationCheckpoint($directory, $job.'-rollback', $key), $control);
        echo json_encode(['old' => $old->version(), 'masterSha256' => hash_final($digest), 'rollback' => $rollback], JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }

    $target = new ObjectTarget($bucket, $action === 'upload' || $action === 'resume' ? $job : $value);
    switch ($action) {
        case 'upload':
        case 'resume':
            $options = new UploadOptions(multipartThreshold: 16 * 1024**2, partBytes: 8 * 1024**2);
            $upload = (new MultipartUploader($storage, $options))->$action($value, $target, $checkpoint, control: $control);
            echo json_encode(['state' => $upload->status()->state(), 'verified' => $upload->status()->verifiedObject(),
                'metrics' => $upload->metrics()], JSON_THROW_ON_ERROR), PHP_EOL;
            break;
        case 'range':
            $snapshot = $storage->head($target);
            if ($snapshot === null || $snapshot->version() === null || $snapshot->version() === 'null') {
                throw new RuntimeException('This example requires a concrete version ID.');
            }
            $hash = hash_init('sha256');
            $metrics = (new ObjectReader($storage))->read($target, $snapshot, new ObjectRange(0, min(65536, $snapshot->bytes())),
                static function ($chunk) use ($hash): void { hash_update($hash, $chunk); }, $control);
            echo json_encode(['version' => $snapshot->version(), 'sha256' => hash_final($hash), 'metrics' => $metrics], JSON_THROW_ON_ERROR), PHP_EOL;
            break;
        case 'abort':
        case 'preview-cleanup':
        case 'release-local':
            $cleanup = new UploadCleanup($storage);
            $details = $cleanup->previewCleanup($checkpoint);
            if ($action === 'abort') $details['abort'] = $cleanup->abandon($target, $checkpoint);
            if ($action === 'release-local') $cleanup->cleanup($checkpoint);
            echo json_encode($details, JSON_THROW_ON_ERROR), PHP_EOL;
            break;
        default:
            exit(2);
    }
} catch (UploadException $error) {
    fwrite(STDERR, json_encode(['reason' => $error->reason(), 'stage' => $error->stage(),
        'retryable' => $error->retryable()], JSON_THROW_ON_ERROR)."\n");
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Example could not finish ('.get_class($error).").\n");
    exit(2);
}
