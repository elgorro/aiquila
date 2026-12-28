<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Command;

use OC\Core\Command\Base;
use OCA\AIquila\Service\Provider\Cloud\CloudSdk;
use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\TaskTypeRegistration;
use OCA\AIquila\SetupCheck\McpServerReachable;
use OCA\AIquila\SetupCheck\ProviderConfigured;
use OCA\AIquila\SetupCheck\ProviderReachable;
use OCA\AIquila\SetupCheck\TextAssistantAvailable;
use OCP\App\IAppManager;
use OCP\SetupCheck\SetupResult;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class DoctorCommand extends Base {

    private const APP_ID = 'aiquila';

    public function __construct(
        private TaskTypeRegistration $taskTypes,
        private IAppManager $appManager,
        private TextAssistantAvailable $textCheck,
        private ProviderConfigured $providerConfigured,
        private ProviderReachable $providerReachable,
        private LLMProviderFactory $providers,
        private CloudSdk $cloudSdk,
        private McpServerReachable $mcpServers,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('aiquila:doctor')
            ->setDescription('Diagnose AIquila integration with Nextcloud Assistant');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $ok = true;

        $output->writeln('<info>AIquila Assistant integration check</info>');
        $output->writeln('');

        $output->writeln('<comment>1. App status</comment>');
        if ($this->appManager->isEnabledForUser(self::APP_ID)) {
            $output->writeln('  <info>✓</info> aiquila enabled');
        } else {
            $output->writeln('  <error>✗</error> aiquila not enabled (run: occ app:enable aiquila)');
            $ok = false;
        }
        $assistantInstalled = $this->appManager->isEnabledForAnyone('assistant');
        $output->writeln($assistantInstalled
            ? '  <info>✓</info> nextcloud/assistant enabled'
            : '  <comment>·</comment> nextcloud/assistant not enabled (optional — AIquila still exposes task types to other consumers)');
        $output->writeln('');

        $output->writeln('<comment>2. TaskProcessing providers registered</comment>');
        $ourProviders = $this->taskTypes->providers();
        if (count($ourProviders) === 0) {
            $output->writeln('  <error>✗</error> no aiquila:* providers registered');
            $output->writeln('    (check nextcloud.log at app boot — likely a DI failure,');
            $output->writeln('     missing vendor/autoload.php, or a PHP extension gap)');
            $ok = false;
        } else {
            $output->writeln(sprintf('  <info>✓</info> %d aiquila:* providers registered', count($ourProviders)));
            foreach ($ourProviders as $p) {
                $output->writeln(sprintf('    - %s → %s', $p->getId(), $p->getTaskTypeId()));
            }
        }
        $output->writeln('');

        $output->writeln('<comment>3. Task types visible to Assistant</comment>');
        $ourTypes = $this->taskTypes->exposedTypes($ourProviders);
        $ourTaskTypeIds = array_map(fn($p) => $p->getTaskTypeId(), $ourProviders);
        if (count($ourTypes) === 0 && count($ourProviders) > 0) {
            $output->writeln('  <error>✗</error> providers registered but no matching task types in IManager::getAvailableTaskTypes()');
            $output->writeln('    (an admin has likely disabled these task types in');
            $output->writeln('     Settings → Administration → Artificial intelligence)');
            $ok = false;
        } elseif (count($ourTypes) === 0) {
            $output->writeln('  <error>✗</error> no AIquila-backed task types exposed');
            $ok = false;
        } else {
            $output->writeln(sprintf('  <info>✓</info> %d AIquila task type(s) exposed to Assistant:', count($ourTypes)));
            foreach ($ourTypes as $t) {
                $output->writeln('    - ' . $t);
            }
            $missing = array_diff(array_unique($ourTaskTypeIds), $ourTypes);
            if (count($missing) > 0) {
                $output->writeln('');
                $output->writeln('  <comment>·</comment> providers registered for task types not present in this Nextcloud:');
                foreach ($missing as $t) {
                    $output->writeln('    - ' . $t . '  (disabled by admin, or task type missing in this NC version)');
                }
            }
        }
        $output->writeln('');

        $output->writeln('<comment>4. Text editor</comment>');
        $text = $this->textCheck->run();
        $output->writeln((in_array($text->getSeverity(), ['success', 'info'], true) ? '  <info>✓</info> ' : '  <comment>!</comment> ') . $text->getDescription());
        $output->writeln('');

        // Steps 5 and 6 print the setup checks of Administration → Overview, so
        // both report the same default provider. They are advisory, as the key
        // check before them was: a fresh install has no provider configured yet.
        $output->writeln('<comment>5. Default provider</comment>');
        $configured = $this->providerConfigured->run();
        $output->writeln($this->formatResult($configured));
        if ($configured->getSeverity() !== SetupResult::SUCCESS) {
            $output->writeln(sprintf(
                '    fields: occ aiquila:configure --show --target-provider=%s',
                $this->providers->getProvider(null)->getId(),
            ));
        }
        $output->writeln('');

        $output->writeln('<comment>6. Default provider connectivity</comment>');
        $output->writeln($this->formatResult($this->providerReachable->run()));
        $output->writeln('');

        // Advisory like steps 5 and 6: the app works without MCP servers.
        $output->writeln('<comment>7. MCP servers</comment>');
        $mcp = $this->mcpServers->run();
        $output->writeln($this->formatResult($mcp));
        if ($mcp->getLinkToDoc() !== null) {
            $output->writeln('    see: ' . $mcp->getLinkToDoc());
        }
        $output->writeln('');

        // Informational only: no cloud provider needs these for key or token auth.
        $output->writeln('<comment>8. Cloud SDKs (optional)</comment>');
        $autoload = $this->cloudSdk->autoloadPath();
        $output->writeln($autoload === ''
            ? '  <comment>·</comment> ' . CloudSdk::SYSTEM_CONFIG_KEY . ' not set'
            : '  <info>·</info> ' . CloudSdk::SYSTEM_CONFIG_KEY . ' = ' . $autoload);
        foreach ([
            CloudSdk::AWS => 'SigV4 and the AWS credential chain for the AWS-hosted Claude providers',
            CloudSdk::GOOGLE => 'service accounts and Application Default Credentials for the Google Cloud providers',
        ] as $package => $enables) {
            $output->writeln($this->cloudSdk->isAvailable($package)
                ? '  <info>✓</info> ' . $package . ' available (' . $enables . ')'
                : '  <comment>·</comment> ' . $package . ' not installed (needed for ' . $enables . ')');
        }
        $output->writeln('');

        if ($ok) {
            $output->writeln('<info>All required checks passed.</info>');
            return 0;
        }
        $output->writeln('<error>One or more required checks failed.</error>');
        return 1;
    }

    private function formatResult(SetupResult $result): string {
        $mark = match ($result->getSeverity()) {
            SetupResult::SUCCESS => '<info>✓</info>',
            SetupResult::INFO => '<comment>·</comment>',
            SetupResult::WARNING => '<comment>!</comment>',
            default => '<error>✗</error>',
        };
        return '  ' . $mark . ' ' . $result->getDescription();
    }
}
