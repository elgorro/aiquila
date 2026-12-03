<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Command;

use OC\Core\Command\Base;
use OCA\AIquila\Service\Pricing\ModelPricing;
use OCA\AIquila\Service\Pricing\ModelRate;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Show the model pricing table the usage cost estimate uses, and override it.
 *
 *   occ aiquila:pricing                                    list every priced model
 *   occ aiquila:pricing set <model> --input-rate=3 --output-rate=15 [--cache-write-rate=3.75] [--cache-read-rate=0.3] [--fast-multiplier=2]
 *   occ aiquila:pricing unpriced <model>                   show the model's tokens without a cost
 *   occ aiquila:pricing unset <model>                      drop the override, back to the shipped rates
 *   occ aiquila:pricing reset                              drop every override
 *
 * Rates are per million tokens in --currency (default USD), stored as given and
 * never converted. See docs/analytics.md.
 */
class PricingCommand extends Base {
    private const ACTIONS = ['list', 'set', 'unpriced', 'unset', 'reset'];

    public function __construct(
        private ModelPricing $pricing,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('aiquila:pricing')
            ->setDescription('Show or override the model prices used to estimate usage cost (per million tokens)')
            ->addArgument('action', InputArgument::OPTIONAL, implode('|', self::ACTIONS), 'list')
            ->addArgument('model', InputArgument::OPTIONAL, 'Model id, as recorded in the usage table')
            ->addOption('input-rate', null, InputOption::VALUE_REQUIRED, 'Uncached input rate')
            ->addOption('output-rate', null, InputOption::VALUE_REQUIRED, 'Output rate')
            ->addOption('cache-write-rate', null, InputOption::VALUE_REQUIRED, 'Cache write rate (default: the input rate)')
            ->addOption('cache-read-rate', null, InputOption::VALUE_REQUIRED, 'Cache read rate (default: the input rate)')
            ->addOption('fast-multiplier', null, InputOption::VALUE_REQUIRED, 'Price multiplier for fast-mode requests')
            ->addOption('currency', null, InputOption::VALUE_REQUIRED, 'ISO 4217 code the rates are in; stored as given, never converted', 'USD')
            ->addOption('json', null, InputOption::VALUE_NONE, 'list: print the table as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $action = $input->getArgument('action');
        $action = is_string($action) ? $action : 'list';
        $model = $input->getArgument('model');
        $model = is_string($model) ? trim($model) : '';
        if (!in_array($action, self::ACTIONS, true)) {
            $output->writeln('<error>Unknown action "' . $action . '"; use one of: ' . implode(', ', self::ACTIONS) . '</error>');
            return self::INVALID;
        }
        if (in_array($action, ['set', 'unpriced', 'unset'], true) && $model === '') {
            $output->writeln('<error>' . $action . ' needs a model id</error>');
            return self::INVALID;
        }

        switch ($action) {
            case 'set':
                try {
                    $rate = ModelRate::fromArray(array_filter([
                        'input' => self::number($input->getOption('input-rate'), 'input-rate'),
                        'output' => self::number($input->getOption('output-rate'), 'output-rate'),
                        'cache_write' => self::number($input->getOption('cache-write-rate'), 'cache-write-rate'),
                        'cache_read' => self::number($input->getOption('cache-read-rate'), 'cache-read-rate'),
                        'fast_multiplier' => self::number($input->getOption('fast-multiplier'), 'fast-multiplier'),
                    ], static fn (?float $v): bool => $v !== null) + ['currency' => self::currency($input->getOption('currency'))]);
                } catch (\InvalidArgumentException $e) {
                    $output->writeln('<error>' . $e->getMessage() . '</error>');
                    return self::INVALID;
                }
                $this->pricing->setOverride($model, $rate);
                $output->writeln("<info>Override set for $model.</info>");
                return self::SUCCESS;

            case 'unpriced':
                $this->pricing->setOverride($model, null);
                $output->writeln("<info>$model is now unpriced: its tokens show without a cost.</info>");
                return self::SUCCESS;

            case 'unset':
                if (!$this->pricing->removeOverride($model)) {
                    $output->writeln("<comment>$model has no override.</comment>");
                    return self::SUCCESS;
                }
                $output->writeln("<info>Override for $model removed.</info>");
                return self::SUCCESS;

            case 'reset':
                $this->pricing->resetOverrides();
                $output->writeln('<info>All overrides removed; the shipped prices apply.</info>');
                return self::SUCCESS;
        }

        return $this->list($input, $output);
    }

    private function list(InputInterface $input, OutputInterface $output): int {
        $table = $this->pricing->describe();
        if ($input->getOption('json') === true) {
            $output->writeln(json_encode($table, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }

        $out = new Table($output);
        $out->setHeaders(['Model', 'Currency', 'Input', 'Output', 'Cache write', 'Cache read', 'Fast ×', 'Source']);
        foreach ($table['models'] as $row) {
            $out->addRow($row['priced']
                ? [$row['model'], $row['currency'], $row['input'], $row['output'], $row['cache_write'], $row['cache_read'], $row['fast_multiplier'] ?? '', $row['source']]
                : [$row['model'], '', '—', '—', '—', '—', '', $row['source'] . ' (unpriced)']);
        }
        $out->render();
        $output->writeln(sprintf('Per million tokens, in each model\'s currency (never converted). Batch API requests cost %s× these rates.', (string)$table['batch_multiplier']));
        return self::SUCCESS;
    }

    private static function currency(mixed $value): string {
        return is_string($value) ? strtoupper(trim($value)) : 'USD';
    }

    private static function number(mixed $value, string $name): ?float {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !is_numeric($value)) {
            throw new \InvalidArgumentException("--$name must be a number");
        }
        return (float)$value;
    }
}
