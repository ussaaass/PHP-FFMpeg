<?php
declare(strict_types=1);

namespace FFMpeg\Color;

/** @internal Presentation and packet coverage are separate assertions. */
final class Probe
{
    public array $facts = ['stream'=>null, 'metadata'=>null, 'frameSide'=>null, 'nclx'=>null, 'vui'=>null];
    public array $checks = [];
    public ?string $stage = null;

    public function __construct(private Session $session, private string $ffmpeg, bool $quick)
    {
        $this->checks = array_fill_keys(['input','declarations','layout','container','vui','stream','packets','static','frames','audio','identity'], 'not_run');
        if ($quick) {
            foreach (['layout','container','vui','stream','packets','static','frames','audio'] as $key) $this->checks[$key] = 'not_requested';
        }
    }

    public function advance(?string $stage): void
    {
        if ($this->stage !== null) $this->checks[$this->stage] = 'passed';
        $this->stage = $stage;
    }

    private static function integer(array $row,string $name): int
    {
        if (!preg_match('/^-?\d{1,12}$/D',(string)($row[$name]??''))) throw new \RuntimeException('clock');
        return (int)$row[$name];
    }

    public function read(string $path, bool $quick): void
    {
        $meta=json_decode($this->session->run('ffprobe',['-v','error','-threads','2','-protocol_whitelist','file','-format_whitelist','mov','-show_streams','-show_format',
            '-show_chapters','-of','json',$path]),true,32,JSON_THROW_ON_ERROR);
        if (!isset($meta['streams'],$meta['format']['format_name']) || !is_array($meta['streams'])) throw new \RuntimeException('record');
        $streams=$meta['streams']; $v=[];
        foreach ($streams as $candidate) {
            if (($candidate['codec_type']??null)==='video') { $v=$candidate; break; }
        }
        $fields=['index','codec_name','codec_tag_string','profile','pix_fmt','bits_per_raw_sample','width','height','sample_aspect_ratio','field_order','has_b_frames','chroma_location',
            'color_range','color_space','color_transfer','color_primaries','avg_frame_rate','r_frame_rate','time_base','start_pts','duration_ts','nb_frames'];
        $this->facts['stream']=array_intersect_key($v,array_flip($fields))+array_fill_keys($fields,null);
        $this->facts['missing']=array_values(array_diff($fields,array_keys($v)));
        $this->facts['format']=$meta['format']['format_name'];
        $this->facts['brand']=$meta['format']['tags']['major_brand']??null;
        $depth=['yuv420p'=>8,'yuv420p10le'=>10][$v['pix_fmt']??'']??null;
        $this->facts['bitDepth']=$depth;
        $this->facts['depthSource']=$depth===null?null:'ffprobe.pix_fmt';
        $this->facts['declaredTransfer']=['smpte2084'=>'PQ','arib-std-b67'=>'HLG','bt709'=>'BT.709'][$v['color_transfer']??'']??null;
        $this->facts['tracks']=count($streams);
        $this->facts['side']=array_map(static fn($row)=>$row['side_data_type']??'unknown',$v['side_data_list']??[]);
        if (!$v) throw new \RuntimeException('video.missing');
        if ($quick) return;
        $this->advance('layout');
        if (!isset($v['codec_name'],$v['pix_fmt'])) throw new \RuntimeException('stream.missing');
        if (!in_array($v['codec_name'],['h264','hevc'],true)) throw new \RuntimeException('codec.unsupported');
        if (($v['index']??null)!==0 || ($v['codec_type']??null)!=='video' || count($streams)>2
            || (isset($streams[1]) && ($streams[1]['codec_type']??null)!=='audio') || !empty($meta['chapters'])
            || !empty($v['disposition']['attached_pic']) || !in_array('mp4',explode(',',$meta['format']['format_name']??''),true)) throw new \RuntimeException('tracks');
        if (preg_match('/DOVI|Dolby/i',implode(' ',$this->facts['side'])) || str_starts_with($v['codec_tag_string']??'','dv')) throw new \RuntimeException('dolby.config');
        if (in_array('ICC Profile',$this->facts['side'],true)) throw new \RuntimeException('icc.unsupported');
        if (in_array('Display Matrix',$this->facts['side'],true)) throw new \RuntimeException('geometry');
        if (preg_match('/HDR10\+|Dynamic HDR|SMPTE.?2094/i',implode(' ',$this->facts['side']))) throw new \RuntimeException('hdr10plus');
        if ($this->facts['side']) throw new \RuntimeException('side.unsupported');
        if (!in_array($this->facts['brand'],['isom','iso2','mp41','mp42'],true)) throw new \RuntimeException('brand');
        if (($v['has_b_frames']??null)!==0) throw new \RuntimeException('reorder');
        if ($v['pix_fmt']!==($v['codec_name']==='hevc'?'yuv420p10le':'yuv420p')) throw new \RuntimeException('pixel.unsupported');
        if (isset($v['bits_per_raw_sample']) && (string)$depth!==(string)$v['bits_per_raw_sample']) throw new \RuntimeException('depth.conflict');
        if (array_diff(['width','height','profile','sample_aspect_ratio','field_order','avg_frame_rate','r_frame_rate','nb_frames','time_base'],array_keys($v))) {
            throw new \RuntimeException('stream.missing');
        }
        if (($v['sample_aspect_ratio']??'')!=='1:1' || ($v['field_order']??'')!=='progressive'
            || !in_array([$v['width'],$v['height']],[[160,90],[320,180],[1280,720],[1920,1080]],true)) throw new \RuntimeException('geometry');
        $n=self::integer($v,'nb_frames');$rate=$v['avg_frame_rate']??'';
        if ($n<1 || $n>90000 || ($v['start_pts']??null)!==0 || !in_array($rate,['25/1','24000/1001'],true)
            || ($v['r_frame_rate']??null)!==$rate || !preg_match('~^1/([1-9]\d{0,7})$~D',$v['time_base']??'',$m)) throw new \RuntimeException('clock');
        [$p,$q]=array_map('intval',explode('/',$rate));$scale=(int)$m[1];$step=intdiv($scale*$q,$p);
        if ($step*$p!==$scale*$q || ($v['duration_ts']??null)!==$step*$n) throw new \RuntimeException('clock');
        $this->facts+=compact('n','p','q','step','scale');
        $this->advance('container');
        $hevc=$v['codec_name']==='hevc';$nal=new Signaling($hevc);$file=@fopen($path,'rb');
        if (!$file) throw new \RuntimeException('identity');
        try {
            [$nclx,$mdat]=$nal->container($file,count($streams));
            $this->facts['nclx']=$nclx;
            $this->advance('vui');
            $this->session->tool('ffmpeg',$this->ffmpeg);
            $trace=$this->session->run('ffmpeg',['-hide_banner','-nostdin','-loglevel','info','-protocol_whitelist','file','-f','mov','-i',$path,
                '-map','0:0','-c','copy','-bsf:v','trace_headers','-frames:v','1','-f','null','-'],null,true);
            $vui=[];
            foreach (['colour_primaries','transfer_characteristics','matrix_coefficients','video_full_range_flag'] as $name) {
                preg_match_all('/^\[trace_headers @ [^\]]+\]\s+\d+\s+'.$name.'\s+[01]+\s+= (\d+)\s*$/m',$trace,$matches);
                if (!$matches[1]) throw new \RuntimeException('vui.missing');
                if (count(array_unique($matches[1]))!==1) throw new \RuntimeException('vui.change');
                $vui[]=(int)$matches[1][0];
            }
            $this->facts['vui']=$vui;
            if ($nclx!==[$vui[0],$vui[1],$vui[2],$vui[3]*128]) throw new \RuntimeException('conflict');
            $this->advance('stream');
            $signal=match ($vui) { [9,16,9,0]=>'PQ',[9,18,9,0]=>'HLG',[1,1,1,0]=>'SDR',default=>throw new \RuntimeException('color') };
            if ($hevc!==($signal!=='SDR') || ($hevc && ($v['profile']??null)!=='Main 10')) throw new \RuntimeException('profile');
            $expected=['pix_fmt'=>$hevc?'yuv420p10le':'yuv420p','color_range'=>'tv','chroma_location'=>'left','color_space'=>$hevc?'bt2020nc':'bt709',
                'color_primaries'=>$hevc?'bt2020':'bt709','color_transfer'=>['PQ'=>'smpte2084','HLG'=>'arib-std-b67','SDR'=>'bt709'][$signal]];
            if (array_diff_key($expected,$v)) throw new \RuntimeException('stream.missing');
            if (array_diff_assoc($expected,$v)) throw new \RuntimeException('stream.conflict');
            $this->advance('packets');
            $i=0;$end=$mdat[0];$side=[];
            $this->session->rows($path,0,'packet=pts,dts,duration,pos,size,flags:packet_side_data=side_data_type',
                static function($r) use ($file,$mdat,$nal,$n,$step,&$i,&$end,&$side) {
                    $size=self::integer($r,'size');$pos=self::integer($r,'pos');
                    if ($size<1 || $size>4194304 || $pos<$end || ($end=$pos+$size)>$mdat[1] || fseek($file,$pos)) throw new \RuntimeException('packet');
                    if ($i>=$n || self::integer($r,'pts')!==$i*$step || self::integer($r,'dts')!==$i*$step || self::integer($r,'duration')!==$step
                        || strpbrk($r['flags']??'','DC')!==false) throw new \RuntimeException('clock');
                    if (!$side) $side=$r['side'];
                    $data=fread($file,$size);
                    if (strlen($data)!==$size) throw new \RuntimeException('truncated');
                    $nal->packet($data,$i++);
                });
            $this->facts['packets']=$i;
            $this->facts['packetSide']=$side;
            if ($i!==$n) throw new \RuntimeException('truncated');
            if ($side) throw new \RuntimeException('packet.side');
            $this->advance('static');
            $nal->checkMetadata($signal);
        } finally { fclose($file);$this->facts['metadata']=$nal->facts(); }
        $this->advance('frames');
        $i=0;
        $this->facts['frameSide']=[];
        $static=$this->facts['metadata']['static'];
        $frameMetadata=[];
        if ($signal==='PQ') {
            $m=$static['mastering'];
            foreach (['red'=>'r','green'=>'g','blue'=>'b','white_point'=>'w'] as $name=>$key) {
                $frameMetadata[$name.'_x']=$m[$key.'X'].'/50000';
                $frameMetadata[$name.'_y']=$m[$key.'Y'].'/50000';
            }
            $frameMetadata += ['min_luminance'=>$m['min'].'/10000','max_luminance'=>$m['max'].'/10000',
                'max_content'=>$static['light']['cll'],'max_average'=>$static['light']['fall']];
        }
        $projection='frame=stream_index,pts,duration,width,height,pix_fmt,sample_aspect_ratio,interlaced_frame,'
            .'color_range,color_space,color_transfer,color_primaries,chroma_location:frame_side_data=side_data_type';
        if ($frameMetadata) $projection.=','.implode(',',array_keys($frameMetadata));
        $this->session->rows($path,0,$projection,
            function($r) use (&$i,$step,$expected,$v,$n,$signal,$frameMetadata) {
                if ($i>=$n || self::integer($r,'pts')!==$i*$step || self::integer($r,'duration')!==$step) throw new \RuntimeException('clock');
                if (array_diff_assoc($expected+['width'=>$v['width'],'height'=>$v['height'],'sample_aspect_ratio'=>'1:1','stream_index'=>0,'interlaced_frame'=>0],$r)) throw new \RuntimeException('frame.color');
                foreach ($r['side'] as $key) {
                    $this->facts['frameSide'][$key]=($this->facts['frameSide'][$key]??0)+1;
                    if (!in_array($key,['Mastering display metadata','Content light level metadata','H.26[45] User Data Unregistered SEI message'],true)) throw new \RuntimeException('frame.side');
                }
                if (array_diff_assoc($frameMetadata,$r)) throw new \RuntimeException('frame.static');
                foreach (['Mastering display metadata','Content light level metadata'] as $key) {
                    if (in_array($key,$r['side'],true)!==($signal==='PQ')) throw new \RuntimeException('frame.static');
                }
                ++$i;
            });
        if ($i!==$n) throw new \RuntimeException('truncated');
        $this->facts['frames']=$i;
        $this->advance('audio');
        $this->facts['audio']=isset($streams[1])?$this->audio($path,$streams[1],intdiv($n*$q*48000,$p),$nal):null;
        $this->facts['matchedSignal']=$signal;
    }

    private function audio(string $path,array $a,int $samples,Signaling $nal): array
    {
        if (array_diff_assoc(['index'=>1,'codec_type'=>'audio','codec_name'=>'aac','profile'=>'LC','channels'=>1,'sample_rate'=>48000,
            'start_pts'=>0,'time_base'=>'1/48000','duration_ts'=>$samples],$a) || !empty($a['side_data_list'])) throw new \RuntimeException('audio');
        $ticks=$nal->audioTicks($samples);
        $pos=-1024;$count=0;$padding=0;$hash=hash_init('sha256');$file=@fopen($path,'rb');
        if (!$file) throw new \RuntimeException('identity');
        try {
            $this->session->rows($path,1,'packet=pts,dts,duration,pos,size,flags:packet_side_data=side_data_type,skip_samples,discard_padding',
                static function($r) use (&$pos,&$count,&$padding,$samples,$hash,$file,$ticks) {
                    if (array_diff($r['side'],['Skip Samples']) || self::integer($r+['skip_samples'=>0],'skip_samples')!==($count?0:1024)) throw new \RuntimeException('audio.priming');
                    if (self::integer($r,'pts')!==$pos || self::integer($r,'dts')!==$pos || strpbrk($r['flags']??'',$count?'DC':'C')!==false) throw new \RuntimeException('audio.pts');
                    $duration=self::integer($r,'duration');$padding=self::integer($r+['discard_padding'=>0],'discard_padding');
                    $remaining=$samples-$pos;
                    if ($remaining<=0 || $padding<0 || $padding>=1024) throw new \RuntimeException('audio.duration');
                    if ($remaining<=1024) {
                        // Some demuxers describe the same trim in both duration and discard_padding.
                        $trim=1024-$remaining;
                        if (!(($duration===$remaining && ($padding===0 || $padding===$trim))
                            || ($duration===1024 && $padding===$trim))) throw new \RuntimeException('audio.duration');
                        $padding=$trim;
                        $duration=$remaining;
                    } elseif ($padding) throw new \RuntimeException('audio.duration');
                    elseif ($duration!==1024) throw new \RuntimeException('audio.duration');
                    if ($ticks->current()!==$duration) throw new \RuntimeException('audio.duration');
                    $ticks->next();
                    $size=self::integer($r,'size');
                    if ($size<1 || $size>65536 || fseek($file,self::integer($r,'pos')) || hash_update_stream($hash,$file,$size)!==$size) throw new \RuntimeException('audio.packet');
                    ++$count;$pos+=$duration;
                });
        } finally { fclose($file); }
        if ($ticks->valid() || $pos!==$samples || $count!==(int)($a['nb_frames']??0)) throw new \RuntimeException('audio.samples');
        $this->session->run('ffmpeg',['-nostdin','-v','error','-xerror','-protocol_whitelist','file','-f','mov','-i',$path,'-map','0:1','-f','null','-']);
        return compact('count','samples','padding')+['priming'=>1024,'digest'=>hash_final($hash)];
    }
}
