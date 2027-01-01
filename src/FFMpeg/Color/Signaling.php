<?php
declare(strict_types=1);

namespace FFMpeg\Color;

/** @internal Strict subset of non-fragmented ISO BMFF with one sample description. */
final class Signaling
{
    private array $events = [];
    private array $static = [];
    private array $parameters = [];
    private int $boxes = 0;
    private int $seiBytes = 0;
    private ?string $problem = null;
    private string $audioTable = '';

    public function __construct(private bool $hevc) {}

    private static function take(string $bytes, int &$pos, int $size): string
    {
        if ($size < 0 || $pos + $size > strlen($bytes)) throw new \RuntimeException('truncated');
        $pos += $size;
        return substr($bytes, $pos - $size, $size);
    }

    private static function length(string $data, int &$pos): int
    {
        return unpack('n', self::take($data, $pos, 2))[1];
    }

    private function children(string $data, int $pos = 0): array
    {
        $result = [];
        while ($pos < strlen($data)) {
            if (++$this->boxes > 512) throw new \RuntimeException('pressure');
            $size = unpack('N', self::take($data, $pos, 4))[1];
            $type = self::take($data, $pos, 4);
            if (in_array($type, ['dvcC','dvvC','dvwC','dvhe','dvh1','dvav','dva1'], true)) {
                throw new \RuntimeException('dolby.config');
            }
            if ($type === 'uuid' || ($type !== 'trak' && isset($result[$type]))) throw new \RuntimeException('box');
            $result[$type][] = self::take($data, $pos, $size - 8);
        }
        return $result;
    }

    public function container($file, int $tracks): array
    {
        $end = fstat($file)['size']; $moov = null; $mdat = null;
        while (ftell($file) < $end) {
            $head = fread($file, 8);
            if (strlen($head) !== 8 || ++$this->boxes > 512) throw new \RuntimeException('truncated');
            [$size,$type] = array_values(unpack('Nsize/a4type', $head));
            if ($size < 8 || ftell($file)+$size-8 > $end) throw new \RuntimeException('truncated');
            if ($type === 'moov' && $moov === null && $size <= 8388608) {
                $moov = $this->children(self::takeFile($file, $size-8));
            } else {
                if ($type === 'mdat' && !$mdat) $mdat = [ftell($file), ftell($file)+$size-8];
                elseif (!in_array($type, ['ftyp','free'], true)) throw new \RuntimeException('box');
                if (fseek($file, $size-8, SEEK_CUR)) throw new \RuntimeException('truncated');
            }
        }
        if (!$mdat || count($moov['trak'] ?? []) !== $tracks || array_diff(array_keys($moov), ['mvhd','trak','udta'])) {
            throw new \RuntimeException('tracks');
        }
        if (isset($moov['udta'])) {
            $udta=$this->children($moov['udta'][0]);
            $meta=$this->children($udta['meta'][0] ?? '',4);
            $tags=$this->children($meta['ilst'][0] ?? '');
            if (array_diff(array_keys($udta),['meta']) || array_diff(array_keys($meta),['hdlr','ilst'])
                || array_diff(array_keys($tags),["\xa9too"])) throw new \RuntimeException('metadata');
        }
        foreach ($moov['trak'] as $i=>$track) {
            $tree=$this->children($track);
            if (array_diff(array_keys($tree),['tkhd','edts','mdia'])) throw new \RuntimeException('tracks');
            if (isset($tree['edts'])) {
                $edit=$this->children($tree['edts'][0])['elst'][0] ?? '';
                if (strlen($edit)!==20 || substr($edit,0,8)!==pack('NN',0,1) || substr($edit,12)!==pack('NN',$i?1024:0,65536)) {
                    throw new \RuntimeException('edit');
                }
            }
            foreach (['mdia','minf','stbl'] as $name) $tree=$this->children($tree[$name][0] ?? '');
            $desc=$tree['stsd'][0] ?? '';
            if (substr($desc,0,8)!==pack('NN',0,1)) throw new \RuntimeException('description');
            $entry=$this->children($desc,8);
            if ($i) {
                if (array_keys($entry)!==['mp4a']) throw new \RuntimeException('audio');
                $this->audioTable=$tree['stts'][0] ?? '';
                continue;
            }
            $type=$this->hevc?'hvc1':'avc1';
            if (array_keys($entry)!==[$type]) throw new \RuntimeException('description');
            $boxes=$this->children($entry[$type][0],78);
            $config=$this->hevc?'hvcC':'avcC';
            if (array_diff(array_keys($boxes),[$config,'colr','pasp','btrt','fiel'])) throw new \RuntimeException('metadata');
            $colr=$boxes['colr'][0] ?? '';
            if (in_array(substr($colr,0,4),['prof','rICC'],true)) throw new \RuntimeException('icc.unsupported');
            if (!isset($boxes['colr'])) throw new \RuntimeException('nclx');
            if (strlen($colr)!==11 || substr($colr,0,4)!=='nclx') throw new \RuntimeException('color');
            $nclx=[...array_values(unpack('n3',substr($colr,4,6))),ord($colr[10])];
            $this->configuration($boxes[$config][0] ?? '');
        }
        return [$nclx,$mdat];
    }

    /** Inspect stored ticks before a demuxer can extend the last packet to the edit duration. */
    public function audioTicks(int $samples): \Generator
    {
        $data=$this->audioTable;
        if (strlen($data)<16 || substr($data,0,4)!==pack('N',0)) throw new \RuntimeException('audio.duration');
        $entries=unpack('N',$data,4)[1];
        $packets=1+intdiv($samples+1023,1024);
        if ($entries>$packets || strlen($data)!==8+8*$entries) throw new \RuntimeException('audio.duration');
        for ($i=0;$i<$entries;++$i) {
            $row=unpack('Ncount/Nticks',$data,8+8*$i);
            if (!$row['count'] || $row['count']>$packets) throw new \RuntimeException('audio.duration');
            for ($j=0;$j<$row['count'];++$j) {
                $ticks=$row['ticks'];
                if (--$packets===0) {
                    $tail=($samples-1)%1024+1;
                    if ($ticks!==1024 && $ticks!==$tail) throw new \RuntimeException('audio.duration');
                    $ticks=$tail;
                }
                yield $ticks;
            }
        }
        if ($packets) throw new \RuntimeException('audio.duration');
    }

    private static function takeFile($file, int $size): string
    {
        if ($size<1 || strlen($data=fread($file,$size))!==$size) throw new \RuntimeException('truncated');
        return $data;
    }

    private function configuration(string $data): void
    {
        $p=0;
        $head=self::take($data,$p,$this->hevc?23:6);
        if (ord($head[0])!==1 || (ord($head[$p-2])&3)!==3) throw new \RuntimeException('config');
        $arrays=$this->hevc?ord($head[22]):2;
        for ($j=0;$j<$arrays;++$j) {
            if ($this->hevc) {
                $type=ord(self::take($data,$p,1))&63;
                $count=self::length($data,$p);
            } else {
                $type=$j?8:7;
                $count=$j?ord(self::take($data,$p,1)):(ord($head[5])&31);
            }
            if ($count>64) throw new \RuntimeException('pressure');
            for ($k=0;$k<$count;++$k) {
                $len=self::length($data,$p);$nal=self::take($data,$p,$len);
                if ($this->type($nal)!==$type) throw new \RuntimeException('config');
                if (in_array($type,$this->hevc?[32,33,34]:[7,8],true)) {
                    $this->parameter($type,$nal,-1);
                } elseif ($this->hevc && in_array($type,[39,40],true)) $this->sei(substr($nal,2),-1);
                else throw new \RuntimeException('config');
            }
        }
        if (!$this->hevc && strlen($data)-$p===4 && ord($data[$p+3])===0) $p+=4;
        if ($p!==strlen($data) || count($this->parameters)!==($this->hevc?3:2)) throw new \RuntimeException('config');
    }

    private function type(string $nal): int
    {
        if (strlen($nal)<($this->hevc?3:2) || ord($nal[0])&128) throw new \RuntimeException('truncated');
        if (!$this->hevc) return ord($nal[0])&31;
        if ((ord($nal[0])&1) || (ord($nal[1])&248)) throw new \RuntimeException('dolby.layer');
        return (ord($nal[0])>>1)&63;
    }

    private function parameter(int $type,string $bytes,int $frame): void
    {
        if (isset($this->parameters[$type])) {
            if ($this->parameters[$type]!==$bytes) throw new \RuntimeException('parameter.change');
            $this->event('identicalParameter',$frame);
        } elseif ($frame>=0) throw new \RuntimeException('parameter.change');
        else $this->parameters[$type]=$bytes;
    }

    public function packet(string $data,int $frame): void
    {
        $p=0;$slices=0;$count=0;
        while ($p<strlen($data)) {
            if (++$count>128) throw new \RuntimeException('pressure');
            $size=unpack('N',self::take($data,$p,4))[1];
            $nal=self::take($data,$p,$size);$type=$this->type($nal);
            if ($this->hevc && in_array($type,[62,63],true)) $this->event('dolby.rpu',$frame,'dolby.rpu');
            elseif (in_array($type,$this->hevc?[39,40]:[6],true)) $this->sei(substr($nal,$this->hevc?2:1),$frame);
            elseif (in_array($type,$this->hevc?[32,33,34]:[7,8],true)) $this->parameter($type,$nal,$frame);
            elseif (in_array($type,$this->hevc?[0,1,16,17,18,19,20,21]:[1,5],true)) ++$slices;
            elseif ($type!==($this->hevc?35:9)) throw new \RuntimeException('nal.unknown');
        }
        if (!$slices) throw new \RuntimeException('truncated');
    }

    private function event(string $key,int $frame,?string $reason=null): void
    {
        $this->events[$key] ??= ['first'=>$frame,'count'=>0];
        $this->events[$key]['last']=$frame;
        ++$this->events[$key]['count'];
        $this->problem ??= $reason;
    }

    private function sei(string $bytes,int $frame): void
    {
        if (strlen($bytes)>65536 || ($this->seiBytes+=strlen($bytes))>8388608) throw new \RuntimeException('pressure');
        $data=preg_replace('/\x00\x00\x03(?=[\x00-\x03])/',"\0\0",$bytes);
        if (!str_ends_with($data,"\x80")) throw new \RuntimeException('truncated');
        $p=0;$data=substr($data,0,-1);
        while ($p<strlen($data)) {
            $fields=[];
            for ($i=0;$i<2;++$i) {
                $value=0;
                do { $v=ord(self::take($data,$p,1));$value+=$v; } while ($v===255);
                $fields[]=$value;
            }
            [$type,$len]=$fields;$v=self::take($data,$p,$len);
            if ($type===4) {
                $kind=str_starts_with($v,"\xb5\x00\x3c\x00\x01\x04")?'hdr10plus':(str_starts_with($v,"\xb5\x00\x31GA94\x03")?'captions':'t35');
                $this->event($kind,$frame,$kind);
            } elseif ($type===147 && $v==="\x12") {
                $this->event('alternativeHLG',$frame);
            } elseif ($type===5 && str_starts_with($v,hex2bin('dc45e9bde6d948b7962cd820d923eeef').'x264 - ')) {
                $this->event('x264',$frame);
            } elseif ($type===137 || $type===144) {
                $key=$type===137?'mastering':'light';
                if ($len!==($type===137?24:4)) throw new \RuntimeException('static.length');
                $values=unpack($type===137?'ngX/ngY/nbX/nbY/nrX/nrY/nwX/nwY/Nmax/Nmin':'ncll/nfall',$v);
                $change=isset($this->static[$key]) && $values!==$this->static[$key];
                $this->event($key,$frame,$change?'static.change':null);
                $this->static[$key]=$values;
            } else $this->event('unknown',$frame,'sei.unknown');
        }
    }

    public function facts(): array
    {
        return ['events'=>$this->events,'static'=>$this->static,'problem'=>$this->problem,'seiBytes'=>$this->seiBytes];
    }

    public function checkMetadata(string $signal): void
    {
        if ($this->problem) throw new \RuntimeException($this->problem);
        if (isset($this->events['alternativeHLG']) && $signal!=='HLG') throw new \RuntimeException('conflict');
        if ($signal!=='PQ') {
            if ($this->static) throw new \RuntimeException('static.unexpected');
            return;
        }
        $m=$this->static['mastering'] ?? null;$l=$this->static['light'] ?? null;
        if (!$m || !$l || $this->events['mastering']['first']>0 || $this->events['light']['first']>0) throw new \RuntimeException('static.missing');
        if (array_slice(array_values($m),0,8)!==[13250,34500,7500,3000,34000,16000,15635,16450]
            || !in_array($m['max'],[4000000,10000000,40000000],true) || $m['min']>10000
            || !$l['fall'] || $l['fall']>$l['cll'] || $l['cll']*10000>$m['max']) throw new \RuntimeException('static.invalid');
    }
}
