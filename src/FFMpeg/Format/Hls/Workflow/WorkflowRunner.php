<?php

namespace FFMpeg\Format\Hls\Workflow;

use FFMpeg\Format\Hls\Encryption\CtrHmacV1\KeyProviderInterface;
use FFMpeg\Format\Hls\Encryption\CtrHmacV1\KeyUriResolverInterface;
use FFMpeg\Format\Hls\Encryption\CtrHmacV1\PlaylistEncryptor;
use FFMpeg\Format\Hls\Workflow\Value\FindingSeverity;
use FFMpeg\Format\Hls\RunReport;
use Symfony\Component\Process\Process;

/** Docker-container workflow executor for finite fMP4 VOD packaging. */
final class WorkflowRunner
{
    private ?WorkflowControl $control = null;
    private ?WorkflowPublication $publication = null;
    private float $duration = 0;
    private ?WorkflowMediaCoverage $coverage = null;
    private $verifier;
    private $ffmpegBinary;
    private $ffprobeBinary;
    private $keyProvider;
    private $keyUriResolver;

    public function __construct(?WorkflowVerifier $verifier = null, string $ffmpegBinary = 'ffmpeg', string $ffprobeBinary = 'ffprobe', ?KeyProviderInterface $keyProvider = null, ?KeyUriResolverInterface $keyUriResolver = null)
    {
        $this->verifier = $verifier ?: new WorkflowVerifier();
        $this->ffmpegBinary = $ffmpegBinary;
        $this->ffprobeBinary = $ffprobeBinary;
        $this->keyProvider = $keyProvider;
        $this->keyUriResolver = $keyUriResolver;
    }

    public function verify(WorkflowPlan $plan): VerificationReport
    {
        $report = $this->verifier->verify($plan);
        $findings = $report->findings();
        foreach ($plan->outputs() as $index => $output) {
            if (!$output instanceof HlsOutput || $output->encryptionProfile()->value() !== 'phpffmpeg-ctr-hmac-v1') { continue; }
            if ($this->keyProvider === null || $this->keyUriResolver === null) {
                $findings[] = new Finding('KEY_PROVIDER_REQUIRED', FindingSeverity::error(), 'CTR/HMAC requires an external KeyProvider and KeyUriResolver.', 'outputs.' . $index, 'Configure application-owned key services before execution.');
            }
        }
        foreach ($plan->inputs() as $id => $path) {
            if (!is_file($path->value())) { continue; }
            if (!in_array(strtolower(pathinfo($path->value(), PATHINFO_EXTENSION)), ['mp4', 'mov', 'm4v'], true)) { continue; }
            try {
                if (!(new Mp4BoxInspector())->inspect($path->value())['faststart']) {
                    $findings[] = new Finding('INPUT_FASTSTART_WILL_BE_NORMALIZED', FindingSeverity::info(), 'Input is not faststart; execution will create and verify a stream-copy intermediate.', 'inputs.' . $id);
                }
            } catch (\Throwable $error) {
                $findings[] = new Finding('INPUT_MP4_BOX_INVALID', FindingSeverity::error(), 'Input failed ISO BMFF box validation.', 'inputs.' . $id, 'Use a valid MP4/MOV file or remux it before running the workflow.');
            }
        }
        foreach ($findings as $finding) {
            if ($finding->severity()->value() === 'error') {
                return new VerificationReport($findings);
            }
        }
        try {
            $probe = new Process([$this->ffprobeBinary, '-version']);
            $this->runProcess($probe);
            if (!$probe->isSuccessful()) {
                $findings[] = new Finding('FFPROBE_UNAVAILABLE', FindingSeverity::error(), 'FFprobe is unavailable in the execution container.', 'tools.ffprobe');
                return new VerificationReport($findings);
            }
            foreach ($plan->inputs() as $id => $path) {
                $streamProbe = new Process([$this->ffprobeBinary, '-v', 'error', '-show_entries', 'stream=codec_type', '-of', 'json', $path->value()]);
                $this->runProcess($streamProbe);
                if (!$streamProbe->isSuccessful()) {
                    $findings[] = new Finding('INPUT_STREAM_PROBE_FAILED', FindingSeverity::error(), 'Unable to inspect the configured media streams.', 'inputs.' . $id, 'Use a readable media file with supported streams.');
                    continue;
                }
                $streamInfo = json_decode($streamProbe->getOutput(), true);
                if (!is_array($streamInfo) || !is_array($streamInfo['streams'] ?? null)) {
                    $findings[] = new Finding('INPUT_STREAM_PROBE_FAILED', FindingSeverity::error(), 'FFprobe returned an invalid stream description.', 'inputs.' . $id, 'Use a readable media file with supported streams.');
                    continue;
                }
                $streamCounts = ['video' => 0, 'audio' => 0, 'subtitle' => 0];
                foreach ($streamInfo['streams'] as $stream) {
                    $type = $stream['codec_type'] ?? null;
                    if (isset($streamCounts[$type])) { ++$streamCounts[$type]; }
                }
                if ($streamCounts['video'] === 0) {
                    $findings[] = new Finding('VIDEO_STREAM_REQUIRED', FindingSeverity::error(), 'The workflow requires a video stream; this V1 API selects the first video stream and optional embedded first audio stream.', 'inputs.' . $id, 'Provide a video file with an embedded audio stream if audio is required.');
                } elseif ($streamCounts['video'] > 1) {
                    $findings[] = new Finding('MULTIPLE_VIDEO_STREAMS_UNSUPPORTED', FindingSeverity::error(), 'The V1 workflow accepts exactly one video stream.', 'inputs.' . $id, 'Select or prepare a source containing one video stream.');
                }
                if ($streamCounts['audio'] > 1 || $streamCounts['subtitle'] > 0) {
                    $findings[] = new Finding('AUXILIARY_MEDIA_STREAMS_UNSUPPORTED', FindingSeverity::error(), 'The V1 workflow accepts at most one embedded audio stream and does not accept subtitle streams.', 'inputs.' . $id, 'Prepare one embedded audio stream and remove or separately package unsupported tracks.');
                }
            }
            foreach ($findings as $finding) {
                if ($finding->severity()->value() === 'error') {
                    return new VerificationReport($findings);
                }
            }
            $ffmpeg = new Process([$this->ffmpegBinary, '-hide_banner', '-encoders']);
            $this->runProcess($ffmpeg);
            if (!$ffmpeg->isSuccessful()) { throw new \RuntimeException('FFmpeg encoder capability query failed.'); }
            $encoderOutput = $ffmpeg->getOutput();
            foreach ($plan->outputs() as $index => $output) {
                if (!$output instanceof HlsOutput) { continue; }
                $required = $output->videoCodec()->value() === 'hevc' ? 'libx265' : 'libx264';
                if (strpos($encoderOutput, $required) === false) {
                    $findings[] = new Finding('ENCODER_UNAVAILABLE', FindingSeverity::error(), sprintf('The configured FFmpeg image does not provide %s.', $required), 'outputs.' . $index, 'Use a Docker image with the selected encoder enabled.');
                }
            }
            $muxers = new Process([$this->ffmpegBinary, '-hide_banner', '-muxers']);
            $this->runProcess($muxers);
            if (!$muxers->isSuccessful() || strpos($muxers->getOutput(), ' hls ') === false) {
                $findings[] = new Finding('HLS_MUXER_UNAVAILABLE', FindingSeverity::error(), 'The FFmpeg image does not provide the HLS muxer.', 'tools.ffmpeg');
            }
        } catch (\Throwable $error) {
            $findings[] = new Finding('FFMPEG_UNAVAILABLE', FindingSeverity::error(), 'Unable to inspect FFmpeg capabilities in the execution container.', 'tools.ffmpeg', 'Check the Docker image and configured binary names.');
        }
        return new VerificationReport($findings);
    }

    public function execute(WorkflowPlan $plan, ?RunReport $runReport = null): WorkflowResult
    {
        $runReport?->begin('workflow');
        try {
            return $this->executePlan($plan, $runReport);
        } catch (\Throwable $error) {
            $runReport?->fail($error);
            throw $error;
        }
    }

    /** Opt-in local recovery at complete rendition boundaries. */
    public function executeResumable(WorkflowPlan $plan, WorkflowCheckpoint $checkpoint, bool $resume = false, ?RunReport $runReport = null, ?WorkflowControl $control = null): WorkflowResult
    {
        $runReport?->assertFresh();
        $worker = clone $this;
        $worker->control = $control ?? new WorkflowControl();
        $worker->control->start();
        return $worker->attempt($plan, $checkpoint, $resume, $runReport);
    }

    private function runProcess(Process $process): void
    {
        if ($this->control) $this->control->run($process);
        else $process->run();
    }

    private function attempt(WorkflowPlan $plan, WorkflowCheckpoint $checkpoint, bool $resume, ?RunReport $runReport): WorkflowResult
    {
        $output = $plan->outputs()[0] ?? null;
        if (count($plan->inputs()) !== 1 || count($plan->outputs()) !== 1 || $plan->steps() || !$output instanceof HlsOutput
            || $output->mode()->value() !== 'master' || $output->container()->value() !== 'fmp4'
            || $output->videoCodec()->value() !== 'h264' || $output->encryptionProfile()->value() !== 'none'
            || $output->publicationMode()->value() !== 'directory' || count($output->renditions()) > 16) {
            throw new \InvalidArgumentException('Recovery requires one clear AVC fMP4 master without steps.');
        }
        $inputs = $plan->inputs();
        $source = reset($inputs)->value();
        if (strtolower(pathinfo($source, PATHINFO_EXTENSION)) !== 'mp4' || !is_file($source) || is_link($source)) {
            throw new \InvalidArgumentException('Recovery requires a regular MP4 input.');
        }
        foreach ($output->renditions() as $track) {
            WorkflowCheckpoint::check((bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $track->id()->value()));
        }
        $this->control->guard();
        $identity = $this->workflowIdentity($source, $output);
        $this->control->guard();
        $validatePublication = function (string $directory, array $state) use ($source, $output, $identity): void {
            $this->control->checkPublication(function () use ($directory, $source, $output, $identity, $state): void {
                $coverage = new WorkflowMediaCoverage($this->ffprobeBinary, $this->control, $source, $identity['streams']);
                foreach ($output->renditions() as $track) {
                    $id = $track->id()->value();
                    $inventory = $state['tracks']['v'.$id]['inventory'];
                    $coverage->rendition($directory.'/v'.$id.'/index.m3u8', $inventory['times'], $track);
                }
            });
        };
        $this->publication = new WorkflowPublication($output->directory()->value());
        try {
            // Signal callbacks during admission may have used the same report.
            $runReport?->assertFresh();
            $checkpoint->begin($identity, $resume, $this->control, $this->publication, $validatePublication);
            return $this->runAdmitted($plan, $checkpoint, $runReport, $source, $identity['streams'], $validatePublication);
        } finally {
            $this->publication->release();
        }
    }

    private function runAdmitted(WorkflowPlan $plan, WorkflowCheckpoint $checkpoint, ?RunReport $runReport,
        string $source, array $streams, \Closure $validatePublication): WorkflowResult
    {
        $success = false;
        try {
            try {
                $runReport?->begin('workflow');
                $state = $checkpoint->status();
                if ($state['status'] === 'publishing') $runReport?->stage('publish');
                $this->control->bind($state, $this->duration);
                if ($state['status'] === 'publishing') {
                    $checkpoint->reconcile($validatePublication);
                    $directory = $this->publication->target();
                    $files = $this->listFiles($directory);
                    $result = new WorkflowResult($directory, $directory.'/master.m3u8', null, [], new VerificationReport([]),
                        $files, [], null, null, ['reconciled' => true]);
                } else {
                    $this->control->guard(true);
                    $checkpoint->stage('source_coverage');
                    $this->coverage = new WorkflowMediaCoverage($this->ffprobeBinary, $this->control, $source, $streams);
                    $result = $this->executePlan($plan, $runReport, $checkpoint);
                }
                $success = true;
            } finally {
                $checkpoint->finish($success);
            }
        } catch (\Throwable $error) {
            if ($runReport?->isRunning()) $runReport->fail($error);
            if ($error instanceof WorkflowMediaCoverageException) throw $error;
            throw new \RuntimeException('Resumable workflow failed; inspect checkpoint status.');
        }
        if (!$runReport) return $result;
        $runReport->complete(['fileCount' => count($result->artifacts()), 'descriptor' => $result->descriptor() !== null]);
        return $result->withRunReport($runReport->jsonSerialize());
    }

    private function workflowIdentity(string $source, HlsOutput $output): array
    {
        $probe = new Process([$this->ffprobeBinary, '-v', 'error', '-show_entries',
            'stream=index,codec_name,codec_type,width,height,pix_fmt,color_space,color_transfer,color_primaries,avg_frame_rate,time_base,duration,channel_layout,sample_rate',
            '-of', 'json', $source]);
        $this->runProcess($probe);
        WorkflowCheckpoint::check($probe->isSuccessful() && strlen($probe->getOutput()) < 65536);
        $streams = json_decode($probe->getOutput(), true, 12, JSON_THROW_ON_ERROR)['streams'];
        foreach ($streams as $stream) {
            if ($stream['codec_type'] === 'video') {
                $this->duration = (float) ($stream['duration'] ?? 0);
                break;
            }
        }
        WorkflowCheckpoint::check($this->duration > 0 && $this->duration <= 8192);
        $target = $output->directory()->value();
        WorkflowCheckpoint::check(realpath(dirname($target)) !== false && !is_link($target));
        $layout = [realpath(dirname($target)), basename($target), $output->assetId()?->value(), 'master/fmp4/none/directory'];
        $tracks = [];
        foreach ($output->renditions() as $r) {
            $tracks[] = [$r->id()->value(), $r->width(), $r->height(), $r->videoBitrate(), $r->audioBitrate()];
        }
        return ['source' => RunReport::fingerprint($source), 'bytes' => filesize($source), 'streams' => $streams,
            'tools' => [hash('sha256', $this->toolVersion($this->ffmpegBinary)), hash('sha256', $this->toolVersion($this->ffprobeBinary))],
            'tracks' => $tracks, 'plan' => hash('sha256', json_encode([$layout, $tracks, 'libx264/aac/2s/v1'], JSON_THROW_ON_ERROR))];
    }

    private function executePlan(WorkflowPlan $plan, ?RunReport $runReport, ?WorkflowCheckpoint $checkpoint = null): WorkflowResult
    {
        $report = $this->verify($plan);
        if ($report->hasBlockingErrors()) {
            throw new \InvalidArgumentException($this->formatFindings($report));
        }
        if (count($plan->inputs()) !== 1 || count($plan->outputs()) !== 1) {
            throw new \InvalidArgumentException('The initial executor supports exactly one input and one HLS output per run.');
        }
        $selectedOutput = $plan->outputs()[0];
        if ($selectedOutput instanceof HlsOutput
            && $selectedOutput->encryptionProfile()->value() === 'phpffmpeg-ctr-hmac-v1'
            && ($this->keyProvider === null || $this->keyUriResolver === null)) {
            throw new \InvalidArgumentException('CTR/HMAC output requires an external KeyProvider and KeyUriResolver before FFmpeg can start.');
        }
        if ($selectedOutput instanceof HlsOutput
            && $selectedOutput->encryptionProfile()->value() === 'phpffmpeg-ctr-hmac-v1'
            && $selectedOutput->mode()->value() !== 'master') {
            throw new \InvalidArgumentException('The current CTR/HMAC publisher requires master-playlist mode.');
        }
        $trim = null;
        $steps = $plan->steps();
        foreach ($steps as $step) {
            if ($step->trim() !== null) {
                if ($trim !== null) { throw new \InvalidArgumentException('Only one trim step is supported per workflow.'); }
                $trim = $step->trim();
            }
        }
        $inputMap = $plan->inputs();
        $firstInput = reset($inputMap);
        $sourcePath = $firstInput->value();
        $runReport?->stage('normalize', ['sourceSha256' => RunReport::fingerprint($sourcePath)]);
        $output = $plan->outputs()[0];
        if (!$output instanceof HlsOutput) { throw new \LogicException('Verified output unexpectedly has an invalid type.'); }
        $directory = $this->publication?->target() ?? $output->directory()->value();
        $parent = dirname(rtrim($directory, DIRECTORY_SEPARATOR));
        $clearStage = $parent . DIRECTORY_SEPARATOR . '.' . basename($directory) . '.clear-' . bin2hex(random_bytes(8));
        if (!mkdir($clearStage, 0700, true)) { throw new \RuntimeException('Unable to create the HLS staging directory.'); }
        $published = false;
        $keyIds = [];
        try {
            $checkpoint?->stage('normalize');
            $normalization = $this->normalizeInput($sourcePath, $clearStage);
            $sourcePath = $normalization->path();
            $hasAudio = $this->hasAudio($sourcePath);
            if (!$hasAudio) {
                foreach ($steps as $step) {
                    if ($step->audioFilter() !== null) {
                        throw new \InvalidArgumentException('Audio processing steps require an input audio stream.');
                    }
                }
            }
            $gopFrames = $this->gopFrames($sourcePath);
            $arguments = $this->buildArguments($sourcePath, $clearStage, $output, $hasAudio, $steps, $trim, $gopFrames);
            $summary = $this->commandSummary($output, $steps, $hasAudio, $normalization->summary());
            if ($runReport) {
                $settings = array_intersect_key($summary, array_flip(['codec', 'container', 'playlistMode', 'audioPresent']));
                foreach ($summary['renditions'] as $track) {
                    unset($track['id']);
                    $settings['renditions'][] = $track;
                }
                $settings['gopFrames'] = $gopFrames;
                $settings['encryption'] = $output->encryptionProfile()->value();
                $settings['publication'] = $output->publicationMode()->value();
                $settings['steps'] = [];
                foreach ($steps as $step) {
                    $settings['steps'][] = match (true) {
                        $step instanceof Trim => ['trim' => $step->trim()],
                        $step instanceof AudioGain => ['gain' => $step->audioFilter()],
                        $step instanceof Crop => ['crop' => $step->videoFilter()],
                        $step instanceof Transpose => ['transpose' => $step->videoFilter()],
                        default => 'custom',
                    };
                }
                $runReport->stage('encode', ['settings' => $settings]);
            }
            if ($checkpoint) {
                $this->encodeStages($checkpoint, $sourcePath, $clearStage, $output, $hasAudio, $gopFrames, $runReport);
            } else {
                $process = new Process($arguments);
                $this->runProcess($process);
                if (!$process->isSuccessful()) {
                    throw new \RuntimeException(sprintf('FFmpeg HLS execution failed (exit %d): %s', $process->getExitCode(), trim($process->getErrorOutput())));
                }
            }
            $master = $clearStage . DIRECTORY_SEPARATOR . 'master.m3u8';
            $runReport?->stage('validate');
            if ($output->mode()->value() === 'media') {
                $master = $clearStage . DIRECTORY_SEPARATOR . 'v0' . DIRECTORY_SEPARATOR . 'index.m3u8';
            }
            if ($output->mode()->value() === 'master') {
                $this->rewriteMasterCodecs($master, $clearStage, $output, $hasAudio);
            }
            $checkpoint?->stage('validate');
            $this->validatePlaylists($clearStage, $output, $hasAudio);
            $ffmpegVersion = $this->toolVersion($this->ffmpegBinary);
            $ffprobeVersion = $this->toolVersion($this->ffprobeBinary);
            $runReport?->stage('publish', ['tools' => ['ffmpeg' => RunReport::version($ffmpegVersion), 'ffprobe' => RunReport::version($ffprobeVersion)]]);
            $descriptor = null;
            $currentVersionPointer = null;
            $versionId = null;
            if ($output->encryptionProfile()->value() === 'phpffmpeg-ctr-hmac-v1') {
                if ($this->keyProvider === null || $this->keyUriResolver === null) {
                    throw new \InvalidArgumentException('CTR/HMAC output requires an external KeyProvider and KeyUriResolver.');
                }
                if ($output->mode()->value() !== 'master') {
                    throw new \InvalidArgumentException('The current CTR/HMAC publisher requires master-playlist mode.');
                }
                $encryptor = new PlaylistEncryptor($this->keyProvider, $this->keyUriResolver);
                $result = $output->publicationMode()->value() === 'versioned'
                    ? $encryptor->encryptMasterPlaylistVersioned($master, $directory, $output->assetId()->value())
                    : $encryptor->encryptMasterPlaylist($master, $directory, $output->assetId()->value());
                $directory = $result->getOutputDirectory();
                $descriptor = $result->getPlaybackDescriptor();
                $master = $result->getMasterPlaylist();
                $currentVersionPointer = $result->getCurrentVersionPointer();
                $versionId = $result->getVersionId();
                foreach ($result->getSegments() as $segment) { $keyIds[] = $segment['keyId']; }
            } else {
                if ($checkpoint) {
                    $checkpoint->stage('publish_prepare');
                    clearstatcache();
                    WorkflowCheckpoint::check($checkpoint->status()['identity'] === $this->workflowIdentity($firstInput->value(), $output));
                    if ($sourcePath !== $firstInput->value() && dirname($sourcePath) === $clearStage) {
                        WorkflowCheckpoint::check(!is_link($sourcePath) && is_file($sourcePath) && unlink($sourcePath));
                    }
                    $checkpoint->publish($clearStage, $this->coverage);
                } elseif (!rename($clearStage, $directory)) { throw new \RuntimeException('Unable to atomically publish the HLS output directory.'); }
                $published = true;
                $master = $directory . substr($master, strlen($clearStage));
            }
            $files = $this->listFiles($directory);
            if (!$checkpoint) $runReport?->complete(['fileCount' => count($files), 'descriptor' => $descriptor !== null]);
            return new WorkflowResult($directory, $master, $descriptor, ['ffmpeg' => $ffmpegVersion, 'ffprobe' => $ffprobeVersion], $report, $files, $keyIds, $currentVersionPointer, $versionId, $summary, $checkpoint ? null : $runReport?->jsonSerialize());
        } finally {
            if (!$published && is_dir($clearStage) && !is_link($clearStage)
                && (!$checkpoint || $checkpoint->status()['status'] !== 'publishing')) {
                $this->removeTree($clearStage);
            }
        }
    }

    private function encodeStages(WorkflowCheckpoint $checkpoint, string $source, string $stage, HlsOutput $output, bool $audio, int $gop,
        ?RunReport $runReport): void
    {
        $master = $stage.'/master.m3u8';
        $lines = ['#EXTM3U', '#EXT-X-VERSION:7'];
        $reference = null;
        foreach ($output->renditions() as $track) {
            $id = $track->id()->value();
            $single = HlsOutput::create($output->directory())->rendition($track);
            $checkpoint->stage('restore:'.$id);
            $saved = $checkpoint->restore($id, $stage);
            if (!$saved) {
                $checkpoint->stage('encode:'.$id);
                $args = $this->buildArguments($source, $stage, $single, $audio, [], null, $gop);
                array_splice($args, 1, 0, ['-nostats', '-progress', 'pipe:1']);
                // Preserve one output frame per input frame when timestamp normalization
                // starts video later than audio. The ordinary executor retains its defaults.
                array_splice($args, -1, 0, ['-fps_mode', 'passthrough']);
                $process = new Process($args);
                $this->control->run($process, $this->duration);
                WorkflowCheckpoint::check($process->isSuccessful());
                WorkflowCheckpoint::check(is_file($master) && !is_link($master) && filesize($master) <= 131072);
                $variants = file($master, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if ($variants === ['#EXTM3U', '#EXT-X-VERSION:7'] && $this->coverage->isSubHalfSecond()) {
                    $variant = null;
                } else {
                    WorkflowCheckpoint::check(is_array($variants) && count($variants) >= 2 && end($variants) === 'v'.$id.'/index.m3u8');
                    $variant = $variants[count($variants) - 2];
                }
            } else {
                $variant = $saved['variant'];
            }
            $checkpoint->stage('validate:'.$id);
            $inventory = RenditionFiles::inspect($stage, $id, $this->control);
            if (!$saved && $this->coverage->isSubHalfSecond() && count($inventory['times']) === 1 && $inventory['times'][0] < 500000) {
                $inventory = RenditionFiles::normalizeShortTarget($stage, $id, $inventory);
            }
            $playlist = $stage.'/v'.$id.'/index.m3u8';
            try {
                [$media, $points] = $this->coverage->rendition($playlist, $inventory['times'], $track);
                $variant ??= $this->coverage->shortVariant($stage.'/v'.$id.'/init_'.$id.'.mp4', $track, $inventory);
            } catch (WorkflowMediaCoverageException $error) {
                $runReport?->stage('validate');
                throw $error;
            }
            WorkflowCheckpoint::check(preg_match('/^#EXT-X-STREAM-INF:[^\r\n]+$/D', $variant)
                && str_contains($variant, 'RESOLUTION='.$track->width().'x'.$track->height()) && str_contains($variant, 'avc1.'));
            $reference ??= $inventory['times'];
            WorkflowCheckpoint::check($reference === $inventory['times']);
            $timing = array_map(static fn ($stream) => array_intersect_key($stream, array_flip(['start_time', 'nb_read_frames', 'avg_frame_rate', 'sample_rate', 'channels'])), $media);
            $timing[] = $points;
            $baseline ??= $timing;
            WorkflowCheckpoint::check($baseline === $timing);
            $checkpoint->accept($id, $stage, $variant, $media, $saved !== null, $inventory);
            $lines[] = $variant;
            $lines[] = 'v'.$id.'/index.m3u8';
        }
        $checkpoint->stage('assemble');
        $body = implode("\n", $lines)."\n";
        WorkflowCheckpoint::check(file_put_contents($master, $body) === strlen($body));
    }

    private function commandSummary(HlsOutput $output, array $steps, bool $hasAudio, array $normalization): array
    {
        $renditions = [];
        foreach ($output->renditions() as $rendition) {
            $renditions[] = [
                'id' => $rendition->id()->value(),
                'width' => $rendition->width(),
                'height' => $rendition->height(),
                'videoBitrate' => $rendition->videoBitrate(),
                'audioBitrate' => $hasAudio ? $rendition->audioBitrate() : null,
            ];
        }
        $stepTypes = [];
        foreach ($steps as $step) { $stepTypes[] = substr(strrchr(get_class($step), '\\'), 1) ?: get_class($step); }
        return [
            'tool' => basename($this->ffmpegBinary),
            'operation' => 'hls-vod-transcode',
            'codec' => $output->videoCodec()->value(),
            'container' => $output->container()->value(),
            'playlistMode' => $output->mode()->value(),
            'audioPresent' => $hasAudio,
            'inputNormalization' => $normalization,
            'typedSteps' => $stepTypes,
            'renditions' => $renditions,
        ];
    }

    private function normalizeInput(string $source, string $staging): FaststartNormalizationResult
    {
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        if (!in_array($extension, ['mp4', 'mov', 'm4v'], true)) {
            return new FaststartNormalizationResult($source, [
                'method' => 'not-applicable',
                'sourceFaststart' => null,
                'outputFaststart' => null,
                'sourceUnchanged' => true,
                'remuxFallbackUsed' => false,
            ]);
        }
        return (new FaststartNormalizer(null, $this->ffmpegBinary, $this->control))->normalizeWithReport($source, $staging);
    }

    private function hasAudio(string $source): bool
    {
        $process = new Process([$this->ffprobeBinary, '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=index', '-of', 'csv=p=0', $source]);
        $this->runProcess($process);
        if (!$process->isSuccessful()) { throw new \RuntimeException('Unable to probe input audio streams: ' . trim($process->getErrorOutput())); }
        return trim($process->getOutput()) !== '';
    }

    private function gopFrames(string $source): int
    {
        $process = new Process([$this->ffprobeBinary, '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=avg_frame_rate', '-of', 'csv=p=0', $source]);
        $this->runProcess($process);
        if (!$process->isSuccessful()) { throw new \RuntimeException('Unable to probe video frame rate for aligned HLS GOP generation.'); }
        $rate = trim($process->getOutput());
        if (!preg_match('/^(\d+)\/(\d+)$/', $rate, $matches) || (int) $matches[2] === 0) { return 48; }
        $frames = (int) round(((int) $matches[1] / (int) $matches[2]) * 2);
        if ($frames < 1 || $frames > 1000) { throw new \UnexpectedValueException('Input frame rate is outside the supported GOP alignment range.'); }
        return $frames;
    }

    private function buildArguments(string $source, string $directory, HlsOutput $output, bool $hasAudio, array $steps, ?array $trim, int $gopFrames): array
    {
        $renditions = $output->renditions();
        $count = count($renditions);
        $args = [$this->ffmpegBinary, '-nostdin', '-hide_banner', '-v', 'error'];
        if ($trim !== null) { $args[] = '-ss'; $args[] = (string) $trim['start']; }
        $args[] = '-i'; $args[] = $source;
        if ($trim !== null) { $args[] = '-t'; $args[] = (string) $trim['duration']; }
        $filters = [];
        $audioFilters = [];
        foreach ($steps as $step) { if ($step->audioFilter() !== null) { $audioFilters[] = $step->audioFilter(); } }
        $splitOutputs = [];
        for ($i = 0; $i < $count; ++$i) { $splitOutputs[] = '[vsrc' . $i . ']'; }
        $filters[] = '[0:v:0]split=' . $count . implode('', $splitOutputs);
        foreach ($renditions as $i => $rendition) {
            $chain = [];
            foreach ($steps as $step) { if ($step->videoFilter() !== null) { $chain[] = $step->videoFilter(); } }
            $chain[] = 'scale=' . $rendition->width() . ':' . $rendition->height() . ':force_original_aspect_ratio=decrease';
            $chain[] = 'pad=' . $rendition->width() . ':' . $rendition->height() . ':(ow-iw)/2:(oh-ih)/2';
            $chain[] = 'setsar=1';
            $filters[] = '[vsrc' . $i . ']' . implode(',', $chain) . '[vout' . $i . ']';
        }
        if ($hasAudio && count($audioFilters) > 0) {
            $audioSplitOutputs = [];
            for ($i = 0; $i < $count; ++$i) { $audioSplitOutputs[] = '[asrc' . $i . ']'; }
            $filters[] = '[0:a:0]asplit=' . $count . implode('', $audioSplitOutputs);
            foreach ($renditions as $i => $rendition) {
                $filters[] = '[asrc' . $i . ']' . implode(',', $audioFilters) . '[aout' . $i . ']';
            }
        }
        $args[] = '-filter_complex';
        $args[] = implode(';', $filters);
        foreach ($renditions as $i => $rendition) {
            $args[] = '-map'; $args[] = '[vout' . $i . ']';
            if ($hasAudio) { $args[] = '-map'; $args[] = count($audioFilters) > 0 ? '[aout' . $i . ']' : '0:a:0'; }
            $args[] = '-c:v:' . $i; $args[] = $output->videoCodec()->value() === 'hevc' ? 'libx265' : 'libx264';
            $args[] = '-b:v:' . $i; $args[] = (string) $rendition->videoBitrate();
            $args[] = '-maxrate:v:' . $i; $args[] = (string) $rendition->videoBitrate();
            $args[] = '-bufsize:v:' . $i; $args[] = (string) ($rendition->videoBitrate() * 2);
            $args[] = '-g:v:' . $i; $args[] = (string) $gopFrames;
            $args[] = '-keyint_min:v:' . $i; $args[] = (string) $gopFrames;
            $args[] = '-sc_threshold:v:' . $i; $args[] = '0';
            $args[] = '-force_key_frames:v:' . $i; $args[] = 'expr:gte(t,n_forced*2)';
            if ($output->videoCodec()->value() === 'hevc') {
                $args[] = '-x265-params:v:' . $i;
                $args[] = 'keyint=' . $gopFrames . ':min-keyint=' . $gopFrames . ':scenecut=0';
            }
            if ($hasAudio) {
                $args[] = '-c:a:' . $i; $args[] = 'aac';
                $args[] = '-b:a:' . $i; $args[] = (string) $rendition->audioBitrate();
            }
        }
        $mapping = [];
        foreach ($renditions as $i => $rendition) {
            $mapping[] = 'v:' . $i . ($hasAudio ? ',a:' . $i : '') . ',name:' . $rendition->id()->value();
        }
        if ($output->mode()->value() === 'master') {
            $args[] = '-master_pl_name'; $args[] = 'master.m3u8';
            $args[] = '-var_stream_map'; $args[] = implode(' ', $mapping);
        } else {
            $args[] = '-var_stream_map'; $args[] = $mapping[0];
        }
        $args = array_merge($args, ['-f', 'hls', '-hls_time', '2', '-hls_playlist_type', 'vod', '-hls_flags', 'independent_segments']);
        $args[] = '-hls_segment_type'; $args[] = $output->container()->value() === 'fmp4' ? 'fmp4' : 'mpegts';
        $args[] = '-hls_fmp4_init_filename';
        $args[] = count($renditions) === 1 ? 'init_' . $renditions[0]->id()->value() . '.mp4' : 'init_%v.mp4';
        $args[] = '-hls_segment_filename'; $args[] = $directory . DIRECTORY_SEPARATOR . 'v%v' . DIRECTORY_SEPARATOR . 'segment_%05d.' . ($output->container()->value() === 'fmp4' ? 'm4s' : 'ts');
        $args[] = $directory . DIRECTORY_SEPARATOR . 'v%v' . DIRECTORY_SEPARATOR . 'index.m3u8';
        return $args;
    }

    private function validatePlaylists(string $stage, HlsOutput $output, bool $hasAudio): void
    {
        $paths = [];
        foreach (glob($stage . DIRECTORY_SEPARATOR . 'v*' . DIRECTORY_SEPARATOR . 'index.m3u8') ?: [] as $playlist) { $paths[] = $playlist; }
        if (count($paths) !== count($output->renditions())) { throw new \RuntimeException('Generated rendition playlist count does not match the workflow plan.'); }
        $timelines = [];
        foreach ($paths as $playlistIndex => $playlist) {
            $lines = file($playlist, FILE_IGNORE_NEW_LINES);
            if ($lines === false || !in_array('#EXT-X-ENDLIST', $lines, true)) { throw new \RuntimeException('Generated media playlist is incomplete or not VOD.'); }
            if ($output->container()->value() === 'fmp4') {
                $mapFound = false;
                foreach ($lines as $line) {
                    if (strpos($line, '#EXT-X-MAP:') !== 0) { continue; }
                    if (!preg_match('/(?:^|,)URI="([^"]+)"/', substr($line, strlen('#EXT-X-MAP:')), $mapMatch)) { throw new \RuntimeException('Generated fMP4 playlist has an invalid initialization map.'); }
                    $mapPath = dirname($playlist) . DIRECTORY_SEPARATOR . $mapMatch[1];
                    if (!is_file($mapPath)) { throw new \RuntimeException('Generated fMP4 playlist references a missing initialization segment.'); }
                    $mapFound = true;
                }
                if (!$mapFound) { throw new \RuntimeException('Generated fMP4 playlist has no initialization map.'); }
            }
            foreach ($lines as $line) {
                if (strpos($line, '#EXTINF:') === 0) {
                    $duration = (float) rtrim(substr($line, strlen('#EXTINF:')), ',');
                    if (!is_finite($duration) || $duration <= 0 || $duration > 2.1) {
                        throw new \RuntimeException(sprintf('Generated HLS segment duration %.6f is outside the 2-second alignment target.', $duration));
                    }
                    $timelines[$playlistIndex][] = $duration;
                }
                if ($line === '' || $line[0] === '#') { continue; }
                $segment = dirname($playlist) . DIRECTORY_SEPARATOR . $line;
                if (!is_file($segment)) { throw new \RuntimeException(sprintf('Playlist references missing media segment "%s".', $line)); }
            }
            $streamProbe = new Process([$this->ffprobeBinary, '-v', 'error', '-show_entries', 'stream=codec_type', '-of', 'json', $playlist]);
            $this->runProcess($streamProbe);
            if (!$streamProbe->isSuccessful()) { throw new \RuntimeException('Unable to probe generated rendition stream mapping: ' . trim($streamProbe->getErrorOutput())); }
            $streamData = json_decode($streamProbe->getOutput(), true);
            $videoStreams = 0;
            $audioStreams = 0;
            foreach (is_array($streamData['streams'] ?? null) ? $streamData['streams'] : [] as $stream) {
                if (($stream['codec_type'] ?? null) === 'video') { ++$videoStreams; }
                if (($stream['codec_type'] ?? null) === 'audio') { ++$audioStreams; }
            }
            if ($videoStreams !== 1 || $audioStreams !== ($hasAudio ? 1 : 0)) {
                throw new \RuntimeException(sprintf('Generated rendition stream mapping is invalid: expected one video and %d audio streams, found %d video and %d audio streams.', $hasAudio ? 1 : 0, $videoStreams, $audioStreams));
            }
        }
            if (count($timelines) > 1) {
            $reference = reset($timelines);
            foreach ($timelines as $timeline) {
                if (count($timeline) !== count($reference)) { throw new \RuntimeException('HLS renditions do not have the same segment boundary count.'); }
                $referenceTime = 0.0;
                $candidateTime = 0.0;
                foreach ($reference as $index => $duration) {
                    $referenceTime += $duration;
                    $candidateTime += $timeline[$index];
                    if (abs($referenceTime - $candidateTime) > 0.05) { throw new \RuntimeException(sprintf('HLS rendition boundary %d is not aligned within 50 ms.', $index)); }
                }
            }
        }
        if ($output->mode()->value() === 'master' && !is_file($stage . DIRECTORY_SEPARATOR . 'master.m3u8')) {
            throw new \RuntimeException('FFmpeg did not generate the requested master playlist.');
        }
        if ($output->mode()->value() === 'master') {
            $masterLines = file($stage . DIRECTORY_SEPARATOR . 'master.m3u8', FILE_IGNORE_NEW_LINES) ?: [];
            $streamInfoCount = 0;
            foreach ($masterLines as $index => $line) {
                if (strpos($line, '#EXT-X-STREAM-INF:') === 0) {
                    ++$streamInfoCount;
                    if (!preg_match('/(?:^|,)CODECS="[^"]+"/', substr($line, strlen('#EXT-X-STREAM-INF:')))) {
                        throw new \RuntimeException('Master playlist variant is missing its RFC 6381 CODECS attribute.');
                    }
                }
                if ($line === '' || $line[0] === '#') { continue; }
                if (!is_file($stage . DIRECTORY_SEPARATOR . $line)) { throw new \RuntimeException(sprintf('Master playlist references missing media playlist "%s".', $line)); }
            }
            if ($streamInfoCount !== count($output->renditions())) { throw new \RuntimeException('Master playlist variant count does not match the configured renditions.'); }
        }
    }

    private function rewriteMasterCodecs(string $masterPath, string $stage, HlsOutput $output, bool $hasAudio): void
    {
        $lines = file($masterPath, FILE_IGNORE_NEW_LINES);
        if ($lines === false) { throw new \RuntimeException('Unable to read generated master playlist for codec validation.'); }
        $renditionIndex = 0;
        foreach ($lines as &$line) {
            if (strpos($line, '#EXT-X-STREAM-INF:') !== 0) { continue; }
            $codecList = null;
            if ($output->videoCodec()->value() === 'hevc') {
                $rendition = $output->renditions()[$renditionIndex] ?? null;
                if ($rendition === null) { throw new \RuntimeException('Master playlist contains an unexpected rendition.'); }
                $initPath = $stage . DIRECTORY_SEPARATOR . 'v' . $rendition->id()->value() . DIRECTORY_SEPARATOR . 'init_' . $rendition->id()->value() . '.mp4';
                $codecList = (new HevcCodecStringResolver())->resolve($initPath, $this->ffprobeBinary);
            } elseif (preg_match('/(?:^|,)CODECS="([^"]+)"/', substr($line, strlen('#EXT-X-STREAM-INF:')), $codecMatch)) {
                $codecList = $codecMatch[1];
            }
            if ($codecList === null || $codecList === '') { throw new \RuntimeException('Unable to determine output codec string for a master playlist variant.'); }
            if ($hasAudio && strpos($codecList, 'mp4a.40.2') === false) { $codecList .= ',mp4a.40.2'; }
            $line = preg_replace('/(?:^|,)CODECS="[^"]*"/', '', $line);
            $line .= ',CODECS="' . $codecList . '"';
            ++$renditionIndex;
        }
        unset($line);
        if ($renditionIndex !== count($output->renditions())) { throw new \RuntimeException('Unable to match generated master playlist variants to configured renditions.'); }
        $contents = implode("\n", $lines) . "\n";
        if (file_put_contents($masterPath, $contents, LOCK_EX) !== strlen($contents)) { throw new \RuntimeException('Unable to write validated codec attributes to master playlist.'); }
    }

    private function toolVersion(string $binary): string
    {
        $process = new Process([$binary, '-version']);
        $this->runProcess($process);
        if (!$process->isSuccessful()) { throw new \RuntimeException(sprintf('Unable to query tool version for "%s".', $binary)); }
        $lines = preg_split('/\r?\n/', trim($process->getOutput()));
        return $lines[0] ?? 'unknown';
    }

    private function formatFindings(VerificationReport $report): string
    {
        $messages = [];
        foreach ($report->findings() as $finding) {
            if ($finding->severity()->value() === 'error') { $messages[] = $finding->code() . ': ' . $finding->message(); }
        }
        return implode("\n", $messages);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) { return; }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') { continue; }
            $child = $path . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($child) && !is_link($child)) { $this->removeTree($child); } else { @unlink($child); }
        }
        @rmdir($path);
    }

    private function listFiles(string $directory): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) { $files[] = $file->getPathname(); }
        }
        sort($files);
        return $files;
    }
}
