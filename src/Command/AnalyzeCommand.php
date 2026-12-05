<?php
declare(strict_types=1);

namespace CakephpToStatic\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Console\ConsoleOutput;
use CakephpToStatic\Analysis\Analyzer;
use RuntimeException;
use stdClass;
use Throwable;

final class AnalyzeCommand extends Command
{
    public static function defaultName(): string
    {
        return 'to_static analyze';
    }

    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Inspect application PHP sources for static-deployment concerns. Does not export data or pages.')
            ->addOption('root', ['help' => 'Application directory to inspect.', 'default' => ROOT])
            ->addOption('config', ['help' => 'Reviewed JSON configuration (default: config/to_static.json under the analyzed root).'])
            ->addOption('format', ['help' => 'Report format.', 'default' => 'text', 'choices' => ['text', 'json']])
            ->addOption('fail-on-review', ['help' => 'Fail for unacknowledged review findings or stale acknowledgments.', 'boolean' => true]);
    }

    public function execute(Arguments $args, ConsoleIo $io): ?int
    {
        // Keep filenames and JSON intact instead of interpreting console markup.
        $io->setOutputAs(ConsoleOutput::RAW);
        try {
            $root = (string)$args->getOption('root');
            $report = (new Analyzer())->analyze($root);
            $configPath = $args->getOption('config');
            $path = $configPath === null ? $root . '/config/to_static.json' : (string)$configPath;
            $reviewed = [];
            if ($configPath !== null || file_exists($path) || is_link($path)) {
                $source = file_get_contents($path);
                if ($source === false) {
                    throw new RuntimeException('Cannot read analysis configuration.');
                }
                $config = json_decode($source, false, 512, JSON_THROW_ON_ERROR);
                if (!$config instanceof stdClass || (property_exists($config, 'reviewedFindings') && !is_array($config->reviewedFindings))) {
                    throw new RuntimeException('reviewedFindings must be a list in a JSON configuration object.');
                }
                $reviewed = $config->reviewedFindings ?? [];
            }
            foreach ($reviewed as $entry) {
                if (!$entry instanceof stdClass || !is_string($entry->rule ?? null) || trim($entry->rule) === ''
                    || !is_string($entry->file ?? null) || trim($entry->file) === ''
                    || !is_int($entry->line ?? null) || $entry->line < 1
                    || !is_string($entry->justification ?? null) || trim($entry->justification) === '') {
                    throw new RuntimeException('Each reviewed finding requires a rule, file, positive line, and nonempty justification.');
                }
            }
            foreach ($report['findings'] as &$finding) {
                if ($finding['severity'] !== 'review') {
                    continue;
                }
                $finding['acknowledged'] = false;
                foreach ($reviewed as $index => $entry) {
                    if ($entry->rule === $finding['rule'] && $entry->file === $finding['file'] && $entry->line === $finding['line']) {
                        $finding['acknowledged'] = true;
                        $finding['justification'] = $entry->justification;
                        unset($reviewed[$index]);
                        break;
                    }
                }
            }
            unset($finding);
            $report['stale_acknowledgments'] = array_values($reviewed);
            if ($args->getOption('format') === 'json') {
                $io->out(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            } else {
                $io->out('Static readiness: ' . $report['status']);
                $io->out('PHP files scanned: ' . $report['files_scanned']);
                foreach ($report['findings'] as $finding) {
                    $io->out(sprintf('[%s] %s:%d %s: %s', $finding['severity'], $finding['file'], $finding['line'], $finding['rule'], $finding['message']));
                    if ($finding['acknowledged'] ?? false) {
                        $io->out('  Acknowledged: ' . $finding['justification']);
                    }
                }
                foreach ($report['stale_acknowledgments'] as $entry) {
                    $io->out(sprintf('[stale acknowledgment] %s:%d %s: %s', $entry->file, $entry->line, $entry->rule, $entry->justification));
                }
                foreach ($report['limitations'] as $limitation) {
                    $io->out('Note: ' . $limitation);
                }
            }
        } catch (Throwable $exception) {
            $io->err('Analysis failed: ' . $exception->getMessage());

            return static::CODE_ERROR;
        }

        $unacknowledged = array_filter($report['findings'], static fn (array $finding): bool =>
            $finding['severity'] === 'review' && !($finding['acknowledged'] ?? false));

        return $args->getOption('fail-on-review') && ($unacknowledged !== [] || $report['stale_acknowledgments'] !== [])
            ? static::CODE_ERROR : static::CODE_SUCCESS;
    }
}
