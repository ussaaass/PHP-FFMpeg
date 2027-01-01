<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

use FFMpeg\Capabilities\FFMpegCapabilities;

final class AccurateClipper
{
    public const AUTO = 'auto';
    public const COPY_ONLY = 'copy';
    public const REENCODE = 'reencode';

    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 300)
    {
        if (!is_finite($timeout) || $timeout<=0 || $ffmpeg==='' || $ffprobe==='') throw new \InvalidArgumentException('Invalid configuration');
    }

    public function clip(string $source, string $target, Interval $interval, mixed $mode = self::AUTO, ?callable $progress = null): ClipResult
    {
        if (func_num_args()>5 || !in_array($mode,[self::AUTO,self::COPY_ONLY,self::REENCODE],true)) throw new \InvalidArgumentException('Invalid clip policy');
        $r = new Execution($this->timeout,$progress);
        $r->report += ['request'=>$interval->jsonSerialize(),'requestedMode'=>$mode,'fallback'=>null];
        $r->report['tolerance'] = ['firstMs'=>0.5, 'audioClockMs'=>1, 'audioSpanExclusiveMs'=>1, 'frames'=>0, 'samples'=>0];
        $input = $dir = null;
        try {
            $source = LocalFile::path($r,$source);
            $target = LocalFile::path($r,$target);
            if (PHP_INT_SIZE!==8 || DIRECTORY_SEPARATOR!=='/' || !str_ends_with($target,'.mkv')) $r->fail('unsupported');
            if (@lstat($target)) $r->fail('conflict');
            $input = new LocalFile($r,$source);
            $r->report['inputBytes'] = filesize($source);
            if (!str_ends_with($source,'.mkv') || @file_get_contents($source,false,null,0,4)!=="\x1a\x45\xdf\xa3") $r->fail('container');
            $r->stage('probe');
            $input->verify();
            $streams = $this->probe($r,$source);
            $r->report['streams'] = $this->properties($r,$streams);
            $r->stage('capabilities');
            $version = $r->run([$this->ffmpeg,'-version']);
            if (!preg_match('/^ffmpeg version n?(\d+)\./',$version,$m)) $r->fail('version');
            $sync = (int)$m[1]>=6 ? ['-fps_mode','passthrough'] : ['-vsync','0'];
            $audio = count($streams)>1;
            $this->requireTools($r,['demuxers'=>['matroska'],'muxers'=>$audio ? ['matroska','rawvideo','s16le'] : ['matroska','rawvideo'],
                'decoders'=>array_column($streams,'codec_name')]);
            $r->stage('scan');
            $input->verify();
            $plan = new Timeline($r,$this->ffprobe,$source,$streams);
            $plan->frames($interval);
            $r->stage('access');
            $input->verify();
            $plan->packets(true);
            $r->report['expected'] = $plan->tracks;
            if ($mode!==self::REENCODE && !$plan->skip) {
                foreach ($plan->tracks as $track) {
                    if ($track['firstPacket']===0 && $track['lastPacket']+1===$track['packets']) continue;
                    $bsfs = FFMpegCapabilities::inventoryNames('bsfs',$r->run([$this->ffmpeg,'-hide_banner','-bsfs']));
                    if (!in_array('noise',$bsfs,true) || !preg_match('/^\s*-drop\s+<string>/m',$r->run([$this->ffmpeg,'-hide_banner','-h','bsf=noise']))) {
                        $plan->skip = 'missing_packet_selector';
                    }
                    break;
                }
            }
            $r->report['copySkipped'] = $mode===self::REENCODE ? 'policy' : $plan->skip;
            if ($plan->skip && $mode===self::COPY_ONLY) $r->fail($plan->skip);
            $copy = $mode!==self::REENCODE && !$plan->skip;
            if ($mode===self::AUTO) $r->report['fallback'] = $plan->skip;
            $r->stage('reference');
            $input->verify();
            $r->report['sourceDigests'] = $this->decoded($r,$source,$streams,$plan,$sync);
            $r->stage('stage');
            $tmp = dirname($target).'/.f13-'.bin2hex(random_bytes(16));
            if (!@mkdir($tmp,0700)) $r->fail('directory');
            $dir = $tmp;
            for ($attempt=0; $attempt<2; ++$attempt) {
                $route = $copy ? self::COPY_ONLY : self::REENCODE;
                $r->stage('prepare');
                $filters = $audio ? ['trim','setpts','atrim','asetpts'] : ['trim','setpts'];
                if (array_column($plan->tracks, 'reblock')) $filters[] = 'asetnsamples';
                if (!$copy) $this->requireTools($r,[
                    'filters'=>$filters,
                    'encoders'=>$audio ? ['ffv1','pcm_s16le'] : ['ffv1'],'decoders'=>$audio ? ['ffv1','pcm_s16le'] : ['ffv1']]);
                $file = $dir.'/'.$route.'.mkv';
                $candidate = null;
                $writing = false;
                try {
                    $r->stage($route);
                    $input->verify();
                    if (@lstat($target) || @lstat($file) || @lstat($file.'.pin')) $r->fail('conflict');
                    $writing = true;
                    $r->report['attempts'][] = ['mode'=>$route,'source'=>'original','codecs'=>$copy ? array_column($streams,'codec_name') : array_map(static fn($i)=>$i ? 'pcm_s16le' : 'ffv1',array_keys($streams))];
                    $r->run($this->command($source,$file,$plan,$copy,$sync,$r->report['streams']));
                    $candidate = new LocalFile($r,$file,true);
                    $r->stage('verify');
                    $candidate->verify();
                    $actual = $this->probe($r,$file);
                    if ($this->properties($r,$actual,true)!==$r->report['streams'] || array_column($actual,'codec_name')!==$r->report['attempts'][$attempt]['codecs']) $r->fail('mapping');
                    $observed = new Timeline($r,$this->ffprobe,$file,$actual);
                    $observed->frames(null);
                    $observed->packets(false);
                    $r->report['attempts'][$attempt]['actual'] = $observed->tracks;
                    $hashes = $this->decoded($r,$file,$actual,$observed,$sync);
                    $r->report['attempts'][$attempt]['digests'] = $hashes;
                    $reason = $this->compare($plan,$observed,$copy);
                    if (!$reason && $hashes!==$r->report['sourceDigests']) $reason = 'content';
                    $candidate->verify();
                    $input->verify();
                    if ($reason) {
                        $r->report['attempts'][$attempt] += ['stage'=>'verify','reason'=>$reason];
                        if (!$copy || $mode!==self::AUTO || !in_array($reason,['endpoint','payload','content'],true)) $r->fail($reason);
                        $r->report['fallback'] = $reason;
                        $copy = false;
                        continue;
                    }
                    $r->stage('publish');
                    $input->verify();
                    $r->report['outputBytes'] = $candidate->publish($target);
                    $r->record();
                    $r->report['actualMode'] = $route;
                    $r->report['verified'] = $r->report['published'] = true;

                    return new ClipResult($r->report);
                } finally {
                    if ($candidate) $candidate->close();
                    elseif ($writing) { @unlink($file.'.pin'); @unlink($file); }
                }
            }
            $r->fail('attempt_limit');
        } catch (ClipException $e) { throw $e; }
        catch (\OverflowException $e) { $r->fail('overflow'); }
        catch (\Throwable $e) { $r->fail('invalid_data'); }
        finally {
            if ($input) $input->close();
            if ($dir) @rmdir($dir);
        }
    }

    private function requireTools(Execution $r, array $sections): void
    {
        foreach ($sections as $section=>$needed) {
            $output = $r->run([$this->ffmpeg,'-hide_banner','-'.$section]);
            try { $names = FFMpegCapabilities::inventoryNames($section,$output); }
            catch (\RuntimeException $e) { $r->fail('inventory_'.$section); }
            foreach ($needed as $name) if (!in_array($name,$names,true)) $r->fail('missing_'.$section.'_'.$name);
        }
    }

    private function probe(Execution $r, string $path): array
    {
        $json = $r->run([$this->ffprobe,'-v','error','-protocol_whitelist','file','-f','matroska','-show_streams','-show_chapters','-count_packets','-of','json',$path]);
        $data = json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if (($data['chapters'] ?? null)!==[] || empty($data['streams']) || count($data['streams'])>3) $r->fail('streams');

        return $data['streams'];
    }

    private function properties(Execution $r, array $streams, bool $output=false): array
    {
        $result = [];
        foreach ($streams as $i=>$s) {
            $flags = array_filter($s['disposition']);
            if ($s['index']!==$i || $s['time_base']!=='1/1000' || !empty($s['side_data_list']) || isset(array_change_key_case($s['tags'] ?? [])['rotate'])
                || array_diff(array_keys($flags),['default','forced'])) $r->fail('properties');
            if (!$i) {
                if ($s['codec_type']!=='video' || !in_array($s['codec_name'],$output ? ['ffv1','h264'] : ['h264'],true)
                    || $s['pix_fmt']!=='yuv420p' || $s['width']%2 || $s['height']%2 || ($s['field_order'] ?? 'progressive')!=='progressive') $r->fail('video');
                $fields = ['width','height','pix_fmt','sample_aspect_ratio','color_space','color_transfer','color_primaries'];
                $s['range'] = $s['color_range'] ?? 'tv';
                $fields[] = 'range';
            } else {
                if ($s['codec_type']!=='audio' || !in_array($s['codec_name'],['pcm_s16le','flac'],true) || $s['sample_fmt']!=='s16'
                    || !empty($s['initial_padding']) || !empty($s['seek_preroll'])
                    || !in_array($s['channels'],[1,2],true) || !in_array($s['sample_rate'],['44100','48000'],true)
                    || isset($s['channel_layout']) && $s['channel_layout']!==($s['channels']===1 ? 'mono' : 'stereo')) $r->fail('audio');
                $fields = ['sample_rate','channels'];
            }
            $result[] = array_intersect_key($s,array_flip($fields)) + ['disposition'=>$flags,'language'=>$s['tags']['language'] ?? 'und','title'=>$s['tags']['title'] ?? null];
        }

        return $result;
    }

    private function base(string $file): array
    {
        return [$this->ffmpeg,'-v','error','-nostdin','-xerror','-copyts','-protocol_whitelist','file','-noautorotate','-threads','1','-f','matroska','-i',$file];
    }

    private function command(string $source, string $file, Timeline $plan, bool $copy, array $sync, array $properties): array
    {
        $args = [...$this->base($source),'-n','-map_metadata','-1','-map_chapters','-1'];
        foreach ($plan->tracks as $i=>$t) {
            $flags = implode('+',array_keys($properties[$i]['disposition']));
            array_push($args,'-map',"0:$i","-map_metadata:s:$i","0:s:$i","-disposition:$i",$flags ?: '0');
            if ($copy) {
                array_push($args,"-c:$i",'copy');
                if ($t['firstPacket']!==0 || $t['lastPacket']+1!==$t['packets']) {
                    array_push($args,"-bsf:$i","noise=drop=not(between(n\\,{$t['firstPacket']}\\,{$t['lastPacket']}))");
                }
            } elseif (!$i) {
                $vf = "trim=start_frame={$t['from']}:end_frame={$t['until']},setpts=PTS-{$plan->shift}";
                $args = [...$args,'-vf',$vf,...$sync,'-enc_time_base:v','1:1000','-c:v','ffv1','-threads:v','1'];
            } else {
                $offset = intdiv($t['outputFirstMs']*$t['rate']+500,1000);
                $block = empty($t['reblock']) ? '' : 'asetnsamples=n=1024:p=0,';
                array_push($args,"-filter:$i","atrim=start_sample={$t['from']}:end_sample={$t['until']},{$block}asetpts=N+$offset","-c:$i",'pcm_s16le');
            }
        }
        if ($copy && $plan->shift) array_push($args,'-output_ts_offset',sprintf('-%d.%03d',intdiv($plan->shift,1000),$plan->shift%1000));

        return [...$args,'-avoid_negative_ts','disabled','-f','matroska',$file];
    }

    /** Raw export only. Slice full source bytes independently of the filter graph. */
    private function decoded(Execution $r, string $path, array $streams, Timeline $timeline, array $sync): array
    {
        $digests = [];
        foreach ($timeline->tracks as $i=>$t) {
            $s = $streams[$i];
            $unit = $i ? 2*$s['channels'] : intdiv($s['width']*$s['height']*3,2);
            $first = Interval::checked($t['from']*$unit);
            $end = Interval::checked($t['until']*$unit);
            $cursor = 0;
            $hash = hash_init('sha256');
            $format = $i ? ['-f','s16le'] : [...$sync,'-threads','1','-f','rawvideo'];
            $r->run([...$this->base($path),'-map',"0:$i",...$format,'-'],static function ($bytes) use (&$cursor,$first,$end,$hash) {
                $left = max($cursor,$first);
                $right = min($cursor+strlen($bytes),$end);
                if ($right>$left) hash_update($hash,substr($bytes,$left-$cursor,$right-$left));
                $cursor += strlen($bytes);
            });
            if ($cursor!==$t['total']*$unit) $r->fail('decoded_size');
            $digests[] = hash_final($hash);
        }

        return $digests;
    }

    private function compare(Timeline $source, Timeline $output, bool $copy): ?string
    {
        foreach ($source->tracks as $i=>$t) {
            $actual = $output->tracks[$i];
            if ($t['count']!==$actual['total'] || $t['outputFirstMs']!==$actual['firstMs']) return 'endpoint';
            if (!$i && ($t['displayDigest']!==$actual['displayDigest'] || $t['selectedDurationMs']!==$actual['durationMs'])) return 'display_clock';
            if ($copy && $t['packetDigest']!==$actual['packetDigest']) return 'payload';
        }

        return null;
    }
}
