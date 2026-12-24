<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Functional;

use FFMpeg\Format\Hls\RunReport;
use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowPlan, WorkflowRunner, WorkflowStepInterface};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WorkflowRunReportTest extends TestCase
{
    public function testWorkflowSnapshotExcludesCustomStepsAndPaths(): void
    {
        if (PHP_OS_FAMILY === 'Windows') self::markTestSkipped('Container paths required.');
        $input = tempnam(sys_get_temp_dir(), 'privateSource');
        $directory = $input . '-out';
        try {
            (new Process(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=25',
                '-t', '1', '-c:v', 'libx264', '-f', 'mp4', $input]))->mustRun();
            $plan = WorkflowPlan::create()->input(InputId::named('privateInput'), ContainerPath::from($input))
                ->step(new class implements WorkflowStepInterface {
                    public function videoFilter(): ?string { return 'null@privateFilter'; }
                    public function audioFilter(): ?string { return null; }
                    public function trim(): ?array { return null; }
                })->output(HlsOutput::create(ContainerPath::from($directory))
                    ->rendition(Rendition::create(RenditionId::named('privateTrack'), 320, 180, 200000)));
            $result = (new WorkflowRunner())->execute($plan, $report = new RunReport());
            self::assertSame($report->jsonSerialize(), $result->runReport());
            self::assertSame(hash_file('sha256', $input), $result->runReport()['sourceSha256']);
            self::assertSame(['custom'], $result->runReport()['settings']['steps']);
            self::assertSame(count($result->artifacts()), $result->runReport()['artifacts']['fileCount']);
            self::assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
        } finally {
            unlink($input);
            if (is_dir($directory)) {
                $files = new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS);
                foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($directory);
            }
        }
    }
}
