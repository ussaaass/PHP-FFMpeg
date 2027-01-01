<?php
require dirname(__DIR__,2).'/vendor/autoload.php';
use FFMpeg\Clipping\{AccurateClipper,Interval,ClipException};

[$script,$source,$target,$request,$mode] = $argv;
$options = json_decode($argv[5] ?? '{}',true,16,JSON_THROW_ON_ERROR);
$progress = static function ($stage) use ($options,$source,$target) {
    if ($stage!==($options['stage'] ?? null)) return;
    $file = glob(dirname($target).'/.f13-*/*.mkv')[0] ?? null;
    $action = $options['action'];
    file_put_contents(dirname($target).'/hits',getmypid().' '.$action."\n",FILE_APPEND);
    if (str_starts_with($action,'source')) $file = $source;
    if (str_ends_with($action,'replace')) {
        $data = file_get_contents($file);
        unlink($file);
        file_put_contents($file,$data);
    } elseif (str_ends_with($action,'rewrite')) {
        $mtime=filemtime($file);
        $h = fopen($file,'r+b');
        fwrite($h,'BAD');
        fclose($h);
        touch($file,$mtime);
    } elseif ($action==='throw') throw new RuntimeException('private');
    elseif ($action==='cancel') return false;
    elseif ($action==='race') file_put_contents($target,'competitor');
    elseif ($action==='slow') usleep(3500000);
    elseif ($action==='lock') chmod(dirname($target),0500);
    elseif ($action==='unlink') unlink($file);
};
try {
    $args=json_decode($request,true,16,JSON_THROW_ON_ERROR);
    if (isset($options['scalar'])) $args[0]=$options['scalar']==='nan' ? NAN : INF;
    $interval = isset($options['duration']) ? Interval::duration(...$args) : Interval::ticks(...$args);
    if ($mode==='legacy') {
        [$a,$b,$hz] = json_decode($request,true);
        $time = FFMpeg\Coordinate\TimeCode::class;
        FFMpeg\FFMpeg::create(['ffmpeg.threads'=>1])->open($source)->clip($time::fromSeconds($a/$hz),$time::fromSeconds(($b-$a)/$hz))->save(new FFMpeg\Format\Video\X264('aac'),$target);
        $report = ['legacy'=>true];
    } else {
        $api = new AccurateClipper($options['ffmpeg'] ?? 'ffmpeg',$options['ffprobe'] ?? 'ffprobe',$options['timeout'] ?? 300);
        $report = $api->clip($source,$target,$interval,$mode,$progress)->jsonSerialize();
    }
} catch (ClipException $e) {
    $report = $e->report();
} catch (InvalidArgumentException|OverflowException $e) {
    $report = ['stage'=>'request','reason'=>get_class($e),'verified'=>false];
}
$report['peak'] = memory_get_peak_usage(true);
echo json_encode($report,JSON_THROW_ON_ERROR),"\n";
