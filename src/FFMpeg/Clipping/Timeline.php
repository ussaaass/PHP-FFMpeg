<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

/** @internal Matroska clock in milliseconds, audio positions in samples. */
final class Timeline
{
    public array $tracks = [];
    public ?string $skip = null;
    private array $probe;
    private int $start = 0;
    private ?int $end = null;
    private int $hz = 1;
    public int $shift = 0;

    public function __construct(private Execution $run, string $ffprobe, private string $path, private array $streams)
    {
        $this->probe = [$ffprobe,'-v','error','-protocol_whitelist','file','-f','matroska'];
    }

    private function number(mixed $value): int
    {
        $n = filter_var($value, FILTER_VALIDATE_INT);
        if ($n === false || $n < 0 || $n > 2147483647) $this->run->fail('clock');

        return $n;
    }

    private function sample(int $boundary, int $first, int $rate): int
    {
        $delta = max(0,$boundary - $first*$this->hz);
        $den = 1000*$this->hz;
        $num = ($delta%$den)*$rate;

        $whole = Interval::checked(intdiv($delta,$den)*$rate);

        return Interval::checked($whole + intdiv($num,$den) + (int)($num%$den !== 0));
    }

    public function frames(?Interval $request): void
    {
        $r = $this->run;
        $origin = $this->number($this->streams[0]['start_pts'] ?? null);
        if ($request) {
            [$this->start,$this->end,$this->hz] = $request->absolute($origin);
            $this->shift = intdiv($this->start,$this->hz) + (int)(2*($this->start%$this->hz)>=$this->hz);
            $r->report += ['originMs'=>$origin, 'subtractMs'=>$this->shift];
        }
        $clock = hash_init('sha256');
        foreach ($this->streams as $i=>$s) {
            $this->tracks[$i] = ['index'=>$i,'codec'=>$s['codec_name'],'timeBase'=>$s['time_base'],'frames'=>0,'total'=>0,'count'=>0];
            if (!$i) continue;
            $first = $this->number($s['start_pts'] ?? null);
            $rate = (int)$s['sample_rate'];
            $this->tracks[$i] += ['rate'=>$rate,'channels'=>$s['channels'],'maxClockNumerator'=>0,
                'from'=>$this->sample($this->start,$first,$rate),
                'until'=>$this->end===null ? PHP_INT_MAX : $this->sample($this->end,$first,$rate)];
        }
        $fields = 'frame=stream_index,pts,pkt_pts,duration,pkt_duration,nb_samples,key_frame,width,height,pix_fmt,channels,sample_fmt:side_data=';
        $r->rows([...$this->probe,'-show_frames','-show_entries',$fields,'-of','compact',$this->path], 'frame',
            function ($f) use ($clock,$r) {
                $i = $this->number($f['stream_index'] ?? null);
                $s = $this->streams[$i] ?? null;
                if (!$s) $r->fail('stream');
                $t = &$this->tracks[$i];
                $pts = $this->number($f['pts'] ?? $f['pkt_pts'] ?? null);
                if (!$t['frames'] && $pts !== $s['start_pts']) $r->fail('origin');
                $t['firstMs'] ??= $pts;
                if ($i === 0) {
                    if (($f['pix_fmt'] ?? '')!=='yuv420p' || (int)$f['width']!==$s['width'] || (int)$f['height']!==$s['height']) $r->fail('format_change');
                    if ($pts <= ($t['lastMs'] ?? -1)) $r->fail('display_order');
                    $t['durationMs'] = $f['duration'] ?? $f['pkt_duration'] ?? null;
                    $time = $pts*$this->hz;
                    if ($time >= $this->start && ($this->end===null || $time<$this->end)) {
                        if (!$t['count']) {
                            $t['from'] = $t['frames'];
                            $t['selectedFirstMs'] = $pts;
                            if (($f['key_frame'] ?? '')!=='1' || $time!==$this->start) $this->skip = 'random_access';
                        }
                        $t['selectedLastMs'] = $pts;
                        $t['selectedDurationMs'] = $t['durationMs'];
                        ++$t['count'];
                        hash_update($clock,($pts-$this->shift).';');
                    } elseif ($t['count'] && !isset($t['nextMs'])) {
                        $t['nextMs'] = $pts;
                        if ($time!==$this->end || ($f['key_frame'] ?? '')!=='1') $this->skip ??= 'end_boundary';
                    }
                    ++$t['total'];
                } else {
                    if (($f['sample_fmt'] ?? '')!=='s16' || (int)$f['channels']!==$t['channels']) $r->fail('format_change');
                    // Each rounded PTS constrains a common phase to [d-rate/2,d+rate/2).
                    // These half-open intervals intersect iff the signed span is < one tick.
                    $d = ($pts - $t['firstMs']) * $t['rate'] - $t['total'] * 1000;
                    $low = $t['minResidual'] = min($t['minResidual'] ?? 0, $d);
                    $high = $t['maxResidual'] = max($t['maxResidual'] ?? 0, $d);
                    $t['maxClockNumerator'] = max(-$low, $high);
                    if ($high - $low >= $t['rate'] || $pts <= ($t['lastMs'] ?? -1)) {
                        $r->report['clockFailure'] = ['track'=>$i, 'ptsMs'=>$pts, 'samples'=>$t['total'],
                            'minResidual'=>$low, 'maxResidual'=>$high, 'rate'=>$t['rate']];
                        $r->fail('audio_clock');
                    }
                    $n = $this->number($f['nb_samples'] ?? null);
                    if (!$n) $r->fail('samples');
                    // A tiny leading fragment can round to the same tick as its successor.
                    $remaining = $t['total'] + $n - $t['from'];
                    if ($remaining > 0 && $remaining * 1000 < $t['rate'] && $t['from'] >= $t['total']) {
                        $t['reblock'] = true;
                    }
                    foreach (['from','until'] as $key) {
                        if ($t[$key]>$t['total'] && $t[$key]<$t['total']+$n) $this->skip ??= 'audio_boundary';
                    }
                    $t['total'] += $n;
                }
                ++$t['frames'];
                $t['lastMs'] = $pts;
            });
        $v = &$this->tracks[0];
        if (!$v['frames'] || !($duration = $this->number($v['durationMs']))) $r->fail('duration');
        $eof = Interval::checked(($v['lastMs']+$duration)*$this->hz);
        if ($this->start >= $eof || $this->end>$eof) $r->fail('range');
        if (!$v['count']) $r->fail('empty_video');
        if ($this->end!==null && $this->end<$eof && !isset($v['nextMs'])) $this->skip ??= 'end_boundary';
        $this->end ??= $eof;
        $v['until'] = $v['from']+$v['count'];
        $v['displayDigest'] = hash_final($clock);
        $v['outputFirstMs'] = $v['selectedFirstMs']-$this->shift;
        $v['outputLastMs'] = $v['selectedLastMs']-$this->shift;
        $v['roundingErrorMs'] = ($this->start-$this->shift*$this->hz)/$this->hz;
        if (!$this->number($v['selectedDurationMs'])) $r->fail('duration');
        foreach ($this->tracks as $i=>&$t) {
            if (!$i) continue;
            if (!$t['frames']) $r->fail('empty_audio');
            $rate = $t['rate'];
            if ($request && $request->jsonSerialize()['end']===null) {
                $t['until'] = $this->sample($this->end,$t['firstMs'],$rate);
                if ($t['until']<$t['total']) $this->skip ??= 'audio_boundary';
            }
            $t['until'] = min($t['until'],$t['total']);
            $t['count'] = $t['until']-$t['from'];
            if ($t['count']<=0) $r->fail('empty_audio');
            // Form the small residual before scaling by Hz, avoiding long-duration products.
            $whole = intdiv($this->start,$this->hz);
            $num = Interval::checked((($t['firstMs']-$whole)*$rate+1000*$t['from'])*$this->hz-($this->start%$this->hz)*$rate);
            $den = $rate*$this->hz;
            $t['outputFirstMs'] = intdiv($num,$den)+(int)(2*($num%$den)>=$den);
            $t['roundingErrorMs'] = ($t['outputFirstMs']*$den-$num)/$den;
            $t['maxClockErrorMs'] = $t['maxClockNumerator']/$rate;
            $t['clockSpanMs'] = ($t['maxResidual'] - $t['minResidual']) / $rate;
        }
    }

    /** Check an unlaced Matroska block with a one-byte track VINT and AVC length prefixes. */
    private function idr(array $packet): bool
    {
        $size = $this->number($packet['size'] ?? null);
        $position = filter_var($packet['pos'] ?? null,FILTER_VALIDATE_INT);
        if ($size>2097152 || !$size || $position===false || $position<0 || $position>PHP_INT_MAX-4) return false;
        $data = @file_get_contents($this->path,false,null,$position+4,$size);
        if (!$data || 'SHA256:'.hash('sha256',$data)!==$packet['data_hash']) return false;
        for ($p=0; $p+4<$size; $p+=4+$length) {
            $length = unpack('N',$data,$p)[1];
            if (!$length || $p+4+$length>$size) return false;
            $type = ord($data[$p+4]) & 31;
            if ($type>=1 && $type<=5) return $type===5;
        }

        return false;
    }

    public function packets(bool $source): void
    {
        $contexts = [];
        foreach ($this->tracks as $i=>$track) $contexts[$i] = hash_init('sha256');
        $r = $this->run;
        $fields = 'packet=stream_index,pts,dts,duration,flags,pos,size,data_hash:side_data=';
        $r->rows([...$this->probe,'-show_packets','-show_data_hash','sha256','-show_entries',$fields,'-of','compact',$this->path], 'packet',
            function ($p) use ($r,$contexts,$source) {
                $i = $this->number($p['stream_index'] ?? null);
                if (!isset($contexts[$i]) || !preg_match('/^SHA256:[a-f0-9]{64}$/D',$p['data_hash'] ?? '')
                    || strpbrk($p['flags'] ?? '', 'CD')!==false) $r->fail('packet');
                $t = &$this->tracks[$i];
                $pts = $this->number($p['pts'] ?? null);
                if (($p['dts'] ?? '')!=='N/A') {
                    $dts = filter_var($p['dts'] ?? null,FILTER_VALIDATE_INT);
                    if ($dts===false || $dts> $pts || $dts<($t['lastDts'] ?? PHP_INT_MIN)) $r->fail('decode_order');
                    $t['lastDts'] = $dts;
                }
                $n = $t['packets'] ?? 0;
                $t['packets'] = $n+1;
                if ($source && ($pts*$this->hz<$this->start || $pts*$this->hz>=$this->end)) return;
                if (!isset($t['firstPacket'])) {
                    $t['firstPacket'] = $n;
                    $t['firstPacketMs'] = $pts;
                    $t['firstDts'] = $p['dts']==='N/A' ? null : $p['dts'];
                    if (!$i && (!str_starts_with($p['flags'],'K') || $pts!==$t['selectedFirstMs'] || !$this->idr($p))) $this->skip ??= 'dependency';
                } elseif ($n!==$t['lastPacket']+1) $this->skip ??= 'dependency';
                $t['lastPacket'] = $n;
                hash_update($contexts[$i],($pts-$this->shift).':'.($p['duration'] ?? '').':'.$p['data_hash']);
            });
        foreach ($this->tracks as $i=>&$t) {
            if (($t['packets'] ?? 0)!==$t['frames'] || $t['frames']!==$this->number($this->streams[$i]['nb_read_packets'] ?? null)) $r->fail('packet_count');
            if (!isset($t['firstPacket'])) $this->skip ??= 'packet_boundary';
            $t['packetDigest'] = hash_final($contexts[$i]);
        }
    }
}
