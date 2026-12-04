<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Migration;

use OCA\AIquila\Service\Provider\MistralProvider;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Moves the instance's Mistral transcription model off a deprecated Voxtral
 * Transcribe id.
 *
 * Saving the admin form stores the transcription model even when it was left
 * at its default, so most instances hold the old default rather than an
 * explicit choice. Deleting the setting puts the instance on
 * MistralProvider::DEFAULT_TRANSCRIBE_MODEL. Any other id is left alone.
 */
class RepairMistralTranscribeModel implements IRepairStep {
    public function __construct(
        private IAppConfig $appConfig,
        private LoggerInterface $logger,
    ) {
    }

    public function getName(): string {
        return 'Move the Mistral transcription model off deprecated Voxtral models';
    }

    public function run(IOutput $output): void {
        try {
            if (!$this->appConfig->hasKey('aiquila', 'mistral_transcribe_model')) {
                return;
            }
            $stored = trim($this->appConfig->getValueString('aiquila', 'mistral_transcribe_model'));
            if (in_array($stored, MistralProvider::DEPRECATED_TRANSCRIBE_MODELS, true)) {
                $this->appConfig->deleteKey('aiquila', 'mistral_transcribe_model');
                $output->info(sprintf('Mistral has deprecated %s; transcription now uses %s.', $stored, MistralProvider::DEFAULT_TRANSCRIBE_MODEL));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila: moving the Mistral transcription model failed', ['exception' => $e]);
            $output->warning('Could not move the Mistral transcription model off a deprecated one: ' . $e->getMessage());
        }
    }
}
