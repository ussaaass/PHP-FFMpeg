<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

use FFMpeg\Capabilities\FFMpegCapabilities;

final class LoudnessNormalizer
{
    private const OUTPUT = ['wav'=>['pcm_s16le','pcm_s24le'],'flac'=>['flac'],'mp3'=>['libmp3lame'],
        'opus'=>['libopus'],'ogg'=>['libvorbis','libopus'],'mp4'=>['aac'],'m4a'=>['aac'],
        'webm'=>['libopus','libvorbis'],'mkv'=>['flac','aac','libopus','libvorbis','libmp3lame','pcm_s16le','pcm_s24le']];

    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 300)
    {
        if (PHP_INT_SIZE !== 8 || DIRECTORY_SEPARATOR !== '/' || !is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('Requires 64-bit POSIX and a positive finite timeout.');
        }
    }

    public function measure(string $source, LoudnessPolicy|array|null $policy = null, ?callable $progress = null): LoudnessResult
    {
        return $this->process($source, null, $policy, $progress);
    }

    /** @param LoudnessPolicy|array<int,LoudnessPolicy>|null $policy Global input stream indices. */
    public function normalize(string $source, string $target, LoudnessPolicy|array|null $policy = null, ?callable $progress = null): LoudnessResult
    {
        return $this->process($source, $target, $policy, $progress);
    }

    private function process(string $source, ?string $target, LoudnessPolicy|array|null $policy, ?callable $progress): LoudnessResult
    {
        $run = new Run($this->timeout, $progress ? \Closure::fromCallable($progress) : null);
        $media = new MediaCheck($run, $this->ffprobe);
        $input = $output = $directory = $temp = null;
        try {
            $run->phase('probe', 0);
            if (!stream_is_local($source) || is_link($source) || !($source = realpath($source))) $run->fail('source');
            $input = new PinnedFile($run, $source);
            $info = $media->inspect($source);
            $audio = array_filter($info['streams'], static fn ($s) => $s['codec_type'] === 'audio');
            if (!$audio) $run->fail('no_audio');
            $selected = is_array($policy) ? $policy : array_fill_keys(array_keys($audio), $policy ?? LoudnessPolicy::create());
            if (!$selected || array_diff_key($selected, $audio)) $run->fail('selection');
            ksort($selected);
            foreach ($selected as $i => $p) {
                if (!$p instanceof LoudnessPolicy || ($p->jsonSerialize()['dualMono'] && $audio[$i]['channels'] !== 1)) $run->fail('policy');
                $s = $audio[$i];
                $run->tracks[$i] = ['streamIndex'=>$i,'policy'=>$p,'verificationStatus'=>'not_run','inputCodec'=>$s['codec_name'],'inputSampleRate'=>(int)$s['sample_rate'],
                    'inputChannels'=>$s['channels'],'inputChannelLayout'=>$s['channel_layout']];
            }
            $run->phase('capabilities', 3);
            $filters = $this->names($run, 'filters');
            foreach (['loudnorm','aresample','aformat','astats','ebur128','ametadata','volume'] as $name) if (!in_array($name, $filters, true)) $run->fail('missing_'.$name);
            if ($target !== null) {
                $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
                if (!isset(self::OUTPUT[$ext]) || !stream_is_local($target) || !($parent = realpath(dirname($target)))) $run->fail('container');
                $target = $parent.'/'.basename($target);
                if (file_exists($target) || is_link($target)) $run->fail('conflict');
                $muxer = ['mkv'=>'matroska','m4a'=>'ipod'][$ext] ?? $ext;
                $list = $run->execute([$this->ffmpeg,'-hide_banner','-muxers']);
                if (!preg_match('/^\s*E\s+'. $muxer .'\s/m', $list)) $run->fail('muxer');
                $encoders = $this->names($run, 'encoders');
            }
            $n = 0;
            foreach ($selected as $i => $p) {
                $run->phase('analyze', 5 + (int)(25*$n/count($selected)), $i, (int)(100*$n/count($selected)));
                $input->check();
                if ($target !== null) $run->tracks[$i]['inputTimeline'] = $media->timeline($source, $audio[$i]);
                $start = hrtime(true);
                $m = $this->read($run, $source, $i, $p);
                $run->tracks[$i]['firstPassSeconds'] = (hrtime(true)-$start)/1e9;
                $silent = $m->integratedLufs() === null && $this->zero($run, $source, $i);
                $run->tracks[$i] += ['input'=>$m,'silent'=>$silent,'unmeasurable'=>!$silent && $m->integratedLufs() === null];
                if ($m->integratedLufs() !== null) {
                    $run->tracks[$i]['inputReference'] = IntegratedMeter::read($run,$this->base($source),$i,
                        $run->tracks[$i]['inputStats']['samples'],(int)$audio[$i]['sample_rate'],$p->jsonSerialize()['dualMono']);
                }
                $input->verify();
                ++$n;
                if ($progress) $run->phase('analyze', 5 + (int)(25*$n/count($selected)), $i, (int)(100*$n/count($selected)));
            }
            if ($target === null) {
                if ($progress) $input->verify();
                return $run->result('measured');
            }
            $run->phase('plan', 30);
            foreach ($run->tracks as $t) if ($t['unmeasurable']) $run->fail('unmeasurable');
            foreach ($run->tracks as $t) if ($t['silent']) return $run->result('skipped_silence');
            $args = [...$this->base($source), '-map','0','-c','copy','-map_chapters','0'];
            // Matroska can start after zero even when there is no earlier video stream.
            if (str_contains($info['format']['format_name'], 'matroska') && (float)($info['format']['start_time'] ?? 0) > 0) {
                $args[] = '-copyts';
            }
            foreach ($info['streams'] as $i => $s) {
                $flags = array_keys(array_filter($s['disposition']));
                array_push($args, '-disposition:'.$i, implode('+',$flags) ?: '0');
                if (!isset($selected[$i])) continue;
                if ($run->tracks[$i]['inputStats']['samples'] < 3*(int)$s['sample_rate']) $run->fail('short');
                $this->configure($run, $args, $ext, $i, $encoders, $source);
            }
            $dir = $parent.'/.f12-'.bin2hex(random_bytes(16));
            if (!@mkdir($dir, 0700)) $run->fail('stage');
            $directory = $dir;
            $temp = $dir.'/media.'.$ext;
            $run->phase('normalize', 35);
            $input->verify();
            $log = $run->execute([...$args,'-n',$temp], true);
            $input->verify();
            $output = new PinnedFile($run, $temp, true);
            foreach ($selected as $i => $p) {
                if ($this->stats($run, $log, $i, $source) !== $run->tracks[$i]['inputStats']) $run->fail('input_mismatch');
                $this->second($run, $i, Measurement::parse($log, $i));
            }
            $run->phase('verifyOutput', 60);
            $output->check();
            $after = $media->inspect($temp);
            $run->phase('integrity', 65);
            $media->compare($info, $after);
            $output->check();
            $n = 0;
            foreach ($selected as $i => $p) {
                $run->phase('verifyLoudness', 70 + (int)(25*$n/count($selected)), $i, (int)(100*$n/count($selected)));
                $output->check();
                $run->tracks[$i]['verificationStatus'] = 'checking';
                $start = hrtime(true);
                $actual = $this->read($run, $temp, $i, $p, true);
                $run->tracks[$i]['encodedLoudnormSeconds'] = (hrtime(true)-$start)/1e9;
                $output->verify();
                $s = $p->jsonSerialize();
                if ($actual->integratedLufs() === null || $actual->truePeakDbtp() === null) $run->fail('encoded_unmeasurable');
                $margin = round($s['truePeak'] - $actual->truePeakDbtp(), 2);
                $run->tracks[$i] += ['encoded'=>$actual,'truePeakMargin'=>$margin];
                $ref = IntegratedMeter::read($run,$this->base($temp),$i,$run->tracks[$i]['encodedStats']['samples'],
                    $run->tracks[$i]['outputSampleRate'],$s['dualMono']);
                $output->verify();
                $delta = round($ref['integrated'] - $s['integrated'], 3);
                $run->tracks[$i] += ['encodedReference'=>$ref,'integratedDeviation'=>$delta,
                    'measurementDisagreement'=>round($actual->integratedLufs()-$ref['integrated'],3)];
                $run->tracks[$i]['verificationStatus'] = 'rejected';
                if ($margin < 0) $run->fail('true_peak');
                if (abs($delta) > $s['tolerance']) $run->fail('integrated');
                if (round(abs($delta)+IntegratedMeter::GUARD,3) > $s['tolerance']) $run->fail('integrated_boundary');
                $this->checkAudio($run, $i);
                $run->tracks[$i]['verificationStatus'] = 'passed';
                ++$n;
                if ($progress) $run->phase('verifyLoudness', 70 + (int)(25*$n/count($selected)), $i, (int)(100*$n/count($selected)));
            }
            $run->phase('publish', 98);
            $input->verify();
            return $run->result('published', $output->publish($target));
        } catch (LoudnessException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $run->fail('invalid_result');
        } finally {
            $input?->close();
            $output?->close();
            if ($temp) @unlink($temp);
            if ($directory) @rmdir($directory);
        }
    }

    private function names(Run $run, string $section): array
    {
        return FFMpegCapabilities::inventoryNames($section, $run->execute([$this->ffmpeg,'-hide_banner','-'.$section]));
    }

    private function base(string $path): array
    {
        return [$this->ffmpeg,'-nostdin','-hide_banner','-nostats','-xerror','-protocol_whitelist','file','-i',$path];
    }

    private function prefix(int $i, int $rate): string
    {
        return "aformat=sample_fmts=dbl:sample_rates=$rate,astats@a$i=measure_perchannel=Zero_crossings_rate+Peak_level:measure_overall=Number_of_samples+Number_of_NaNs+Number_of_Infs,";
    }

    private function stats(Run $run, string $log, int $i, string $path): array
    {
        if (!preg_match('/^Input #0, [^\r\n]+, from \x27'.preg_quote($path, '/').'\x27:/m', $log)) $run->fail('wrong_input');
        $prefix = '/^\[astats@a'.$i.' @ [a-fA-F0-9x]+\] ';
        $n = $run->tracks[$i]['inputChannels'];
        if (preg_match($prefix.'Number of (?:NaNs|Infs): [1-9]/m', $log)) $run->fail('invalid_samples');
        if (preg_match_all($prefix.'Peak level dB: (-?\d+(?:\.\d+)?|-inf)\s*$/m', $log, $peaks) !== $n
            || preg_match_all($prefix.'Zero crossings rate: ([\d.]+)\s*$/m', $log, $rates) !== $n
            || !preg_match($prefix.'Number of samples: (\d+)/m', $log, $samples) || !(int)$samples[1]) $run->fail('stats');
        return ['samples'=>(int)$samples[1],'zeroCrossings'=>array_map('floatval',$rates[1]),
            'peakDbfs'=>array_map(static fn ($v) => $v === '-inf' ? null : (float)$v, $peaks[1])];
    }

    private function checkAudio(Run $run, int $i): void
    {
        $t = $run->tracks[$i];
        $a = $t['inputStats'];
        $b = $t['encodedStats'];
        $r = $t['inputSampleRate'];
        $s = $t['outputSampleRate'];
        if (abs($a['samples']/$r - $b['samples']/$s) > .002 + 2304/min($r,$s)) $run->fail('sample_duration');
        foreach ($a['peakDbfs'] as $k => $peak) {
            if (($peak === null) !== ($b['peakDbfs'][$k] === null)) $run->fail('silent_channel');
            // A coarse wrong-track detector, not a perceptual identity test.
            $hz = $a['zeroCrossings'][$k]*$r;
            if (abs($hz - $b['zeroCrossings'][$k]*$s) > max(350, .65*$hz)) $run->fail('channel_content');
        }
    }

    private function read(Run $run, string $path, int $i, LoudnessPolicy $p, bool $encoded = false): Measurement
    {
        $prefix = $this->prefix($i, $run->tracks[$i][$encoded ? 'outputSampleRate' : 'inputSampleRate']);
        $log = $run->execute([...$this->base($path),'-map','0:'.$i,'-af',$prefix.$p->filter($i),'-f','null','-'], true);
        $stats = $this->stats($run, $log, $i, $path);
        $timeline = $run->tracks[$i][$encoded ? 'outputTimeline' : 'inputTimeline'] ?? null;
        if ($timeline && $stats['samples'] !== $timeline['samples']) $run->fail('timeline_samples');
        $run->tracks[$i][$encoded ? 'encodedStats' : 'inputStats'] = $stats;
        return Measurement::parse($log, $i);
    }

    private function zero(Run $run, string $source, int $i): bool
    {
        $scan = new DigitalSilence();
        $run->execute([...$this->base($source),'-v','error','-map','0:'.$i,'-f','f64le','-'], false,
            [$scan, 'consume']);
        return $scan->complete($run->tracks[$i]['inputStats']['samples'] * $run->tracks[$i]['inputChannels']);
    }

    private function configure(Run $run, array &$args, string $ext, int $i, array $encoders, string $source): void
    {
        $t = &$run->tracks[$i];
        $p = $t['policy'];
        $s = $p->jsonSerialize();
        $encoder = $s['encoder'] ?? self::OUTPUT[$ext][0];
        if (!in_array($encoder, self::OUTPUT[$ext], true)) $run->fail('encoder_container');
        if (!in_array($encoder, $encoders, true)) $run->fail('missing_encoder');
        $rate = $s['sampleRate'] ?? $t['inputSampleRate'];
        if ($encoder === 'libopus' && $rate !== 48000) $run->fail('opus_rate');
        $gain = round($s['integrated'] - $t['input']->integratedLufs(), 2);
        if ($t['input']->integratedLufs() > 0) $run->fail('measured_range');
        if ($gain > $s['maxGain']) $run->fail('gain');
        $referenceGain = round($s['integrated']-$t['inputReference']['integrated'],3);
        if ($referenceGain > $s['maxGain']) $run->fail('gain');
        // Mirror loudnorm's linear eligibility. Keep all five pass-one values intact.
        $m = $t['input']->jsonSerialize();
        $linear = $s['mode'] !== LoudnessPolicy::DYNAMIC && $m['input_lra'] > 0 && $m['input_lra'] <= $s['range']
            && $m['input_thresh'] != -70 && $m['input_i'] != 0 && $m['input_tp']+$gain <= $s['truePeak'];
        // With zero LRA FFmpeg falls back to dynamic even for steady channels.
        // Channel weighting can then differ substantially (notably 2.1 and 7.1).
        $surround = $t['inputChannels'] > 2 && $m['input_lra'] == 0 && abs($referenceGain-$gain) > .3;
        $trim = $linear || $surround ? round($referenceGain-$gain,3) : 0.;
        $filter = $this->prefix($i, $t['inputSampleRate']).$p->filter($i, $t['input']);
        // After a silent lead-in a range-triggered fallback can over-attenuate.
        // Preview the bound pass once at the original rate, without encoding.
        if ($s['mode'] !== LoudnessPolicy::LINEAR_ONLY && $m['input_lra'] > $s['range']
            && $m['target_offset'] < -$s['tolerance'] && $rate === $t['inputSampleRate']) {
            $t['preview'] = IntegratedMeter::read($run,$this->base($source),$i,$t['inputStats']['samples'],
                $rate,$s['dualMono'],$filter.',aresample='.$rate.',');
            $trim = round($s['integrated']-$t['preview']['integrated'],3);
            if ($trim > $s['maxGain']) $run->fail('gain');
        }
        if ($trim > 0 && $m['input_tp']+$referenceGain > $s['truePeak']) $trim = 0.;
        $t += ['referenceGain'=>$referenceGain,'postGain'=>$trim,'gainMode'=>$linear ? 'linear' : 'dynamic'];
        $codec = ['libopus'=>'opus','libvorbis'=>'vorbis','libmp3lame'=>'mp3'][$encoder] ?? $encoder;
        $t += ['gain'=>$gain,'requestedMode'=>$s['mode'],'outputCodec'=>$codec,'outputSampleRate'=>$rate,'attempts'=>1];
        if ($trim != 0) $filter .= ',volume='.number_format($trim,3,'.','').'dB:precision=double';
        $filter .= ',aresample='.$rate.',aformat=channel_layouts='.$t['inputChannelLayout'];
        array_push($args, '-filter:'.$i, $filter, '-c:'.$i, $encoder, '-ar:'.$i, (string)$rate);
        if ($s['kbps'] !== null) {
            if (in_array($codec, ['flac','pcm_s16le','pcm_s24le'], true)) $run->fail('bitrate');
            array_push($args, '-b:'.$i, $s['kbps'].'k');
        }
    }

    private function second(Run $run, int $i, Measurement $filter): void
    {
        $t = &$run->tracks[$i];
        $s = $t['policy']->jsonSerialize();
        $first = $t['input'];
        $dynamic = $filter->mode() === 'dynamic';
        $fallback = $dynamic && $s['mode'] !== LoudnessPolicy::DYNAMIC;
        $reason = $first->rangeLu() > $s['range'] ? 'range' : ($first->truePeakDbtp()+$t['gain'] > $s['truePeak'] ? 'peak' : 'filter');
        $t += ['filter'=>$filter,'actualMode'=>$filter->mode(),'fallback'=>$fallback,'fallbackReason'=>$fallback ? $reason : null];
        if ($filter->integratedLufs() === null || ($dynamic && $s['mode'] === LoudnessPolicy::LINEAR_ONLY)
            || ($t['postGain'] != 0 && $filter->mode() !== $t['gainMode'])
            || (!$dynamic && $s['mode'] === LoudnessPolicy::DYNAMIC)) $run->fail('mode');
    }
}
