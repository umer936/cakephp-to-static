<?php
declare(strict_types=1);

namespace CakephpToStatic\Test;

use Cake\Console\ConsoleIo;
use Cake\Console\TestSuite\StubConsoleOutput;
use CakephpToStatic\Command\AnalyzeCommand;
use CakephpToStatic\Plugin;
use PHPUnit\Framework\TestCase;

final class AnalyzeCommandTest extends TestCase
{
    private string $root;
    private StubConsoleOutput $out;
    private StubConsoleOutput $err;
    private ConsoleIo $io;

    protected function setUp(): void
    {
        if (!defined('ROOT')) {
            define('ROOT', dirname(__DIR__));
        }
        $this->root = sys_get_temp_dir() . '/cakephp-to-static-command-' . bin2hex(random_bytes(8));
        foreach (['src', 'templates', 'config'] as $directory) {
            mkdir($this->root . '/' . $directory, 0700, true);
        }
        file_put_contents($this->root . '/src/Example.php', '<?php $request->getSession();');
        $this->out = new StubConsoleOutput();
        $this->err = new StubConsoleOutput();
        $this->io = new ConsoleIo($this->out, $this->err);
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/src/Example.php');
        if (file_exists($this->root . '/config/to_static.json')) {
            unlink($this->root . '/config/to_static.json');
        }
        foreach (['src', 'templates', 'config'] as $directory) {
            rmdir($this->root . '/' . $directory);
        }
        rmdir($this->root);
    }

    public function testTextCommandReportsFindingsWithoutFailingByDefault(): void
    {
        $code = (new AnalyzeCommand())->run(['--root', $this->root], $this->io);

        self::assertSame(0, $code);
        self::assertStringContainsString('Static readiness: needs-review', $this->out->output());
        self::assertStringContainsString('src/Example.php:1 request.context', $this->out->output());
        self::assertSame('', $this->err->output());
    }

    public function testJsonCommandAndCiExitCode(): void
    {
        $code = (new AnalyzeCommand())->run(['--root', $this->root, '--format', 'json', '--fail-on-review'], $this->io);
        $report = json_decode($this->out->output(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $code);
        self::assertSame('needs-review', $report['status']);
        self::assertSame('request.context', $report['findings'][0]['rule']);
    }

    public function testInvalidDirectoryFailsWithErrorOutput(): void
    {
        $code = (new AnalyzeCommand())->run(['--root', $this->root . '/missing'], $this->io);

        self::assertSame(1, $code);
        self::assertSame('', $this->out->output());
        self::assertStringContainsString('Analysis failed:', $this->err->output());
    }

    public function testExactAcknowledgmentPassesAndIsReported(): void
    {
        $this->config([['rule' => 'request.context', 'file' => 'src/Example.php', 'line' => 1, 'justification' => 'Reviewed for static output']]);
        $code = (new AnalyzeCommand())->run(['--root', $this->root, '--format', 'json', '--fail-on-review'], $this->io);
        $report = json_decode($this->out->output(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $code);
        self::assertSame('needs-review', $report['status']);
        self::assertTrue($report['findings'][0]['acknowledged']);
        self::assertSame('Reviewed for static output', $report['findings'][0]['justification']);
        self::assertSame([], $report['stale_acknowledgments']);
    }

    public function testStaleAcknowledgmentAndUnmatchedFindingFail(): void
    {
        $this->config([['rule' => 'request.context', 'file' => 'src/Example.php', 'line' => 2, 'justification' => 'Old review']]);
        $code = (new AnalyzeCommand())->run(['--root', $this->root, '--format', 'json', '--fail-on-review'], $this->io);
        $report = json_decode($this->out->output(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $code);
        self::assertFalse($report['findings'][0]['acknowledged']);
        self::assertCount(1, $report['stale_acknowledgments']);
    }

    public function testRuleAndFileMustAlsoMatchExactly(): void
    {
        $this->config([
            ['rule' => 'middleware.stateful', 'file' => 'src/Example.php', 'line' => 1, 'justification' => 'Different rule'],
            ['rule' => 'request.context', 'file' => 'src/Other.php', 'line' => 1, 'justification' => 'Different file'],
        ]);
        $code = (new AnalyzeCommand())->run(['--root', $this->root, '--format', 'json', '--fail-on-review'], $this->io);
        $report = json_decode($this->out->output(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $code);
        self::assertFalse($report['findings'][0]['acknowledged']);
        self::assertCount(2, $report['stale_acknowledgments']);
    }

    public function testStaleAcknowledgmentFailsEvenWhenAllFindingsAreAcknowledged(): void
    {
        $entry = ['rule' => 'request.context', 'file' => 'src/Example.php', 'line' => 1, 'justification' => 'Reviewed'];
        $this->config([$entry, $entry]);
        $code = (new AnalyzeCommand())->run(['--root', $this->root, '--fail-on-review'], $this->io);

        self::assertSame(1, $code);
        self::assertStringContainsString('[stale acknowledgment]', $this->out->output());
    }

    public function testRejectsAcknowledgmentWithoutJustification(): void
    {
        $this->config([['rule' => 'request.context', 'file' => 'src/Example.php', 'line' => 1, 'justification' => '  ']]);
        $code = (new AnalyzeCommand())->run(['--root', $this->root, '--fail-on-review'], $this->io);

        self::assertSame(1, $code);
        self::assertStringContainsString('nonempty justification', $this->err->output());
    }

    private function config(array $reviewed): void
    {
        file_put_contents($this->root . '/config/to_static.json', json_encode(['reviewedFindings' => $reviewed], JSON_THROW_ON_ERROR));
    }

    public function testPluginEntryPointAndCommandName(): void
    {
        $plugin = new Plugin(['name' => 'CakephpToStatic']);

        self::assertSame('CakephpToStatic', $plugin->getName());
        self::assertSame('to_static analyze', AnalyzeCommand::defaultName());
    }
}
