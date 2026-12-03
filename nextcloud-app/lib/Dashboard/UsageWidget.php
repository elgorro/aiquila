<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Dashboard;

use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\Pricing\CostEstimate;
use OCA\AIquila\Service\Pricing\MoneyFormatter;
use OCA\AIquila\Service\Pricing\UsageCost;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;

/**
 * Dashboard widget summarising token usage for the current user
 * (today / this week / all time) and what it cost, with a link to the usage
 * export in the personal settings.
 *
 * The cost is an estimate from the model pricing table (UsageCost). Tokens of
 * a model without a price are counted but left out of the cost, and the item
 * says so; a period with no priced tokens shows tokens only.
 */
class UsageWidget extends AbstractAIquilaWidget implements IAPIWidgetV2, IButtonWidget {
    private const DAY = 86400;
    private const WEEK = 604800;

    public function __construct(
        IL10N $l10n,
        IURLGenerator $urlGenerator,
        IUserSession $userSession,
        private readonly UsageStatMapper $usageStatMapper,
        private readonly ITimeFactory $timeFactory,
        private readonly UsageCost $usageCost,
        private readonly MoneyFormatter $money,
    ) {
        parent::__construct($l10n, $urlGenerator, $userSession);
    }

    public function getId(): string {
        return 'aiquila_usage';
    }

    public function getTitle(): string {
        return $this->l10n->t('AIquila token usage');
    }

    public function getOrder(): int {
        return 30;
    }

    public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
        $now = $this->timeFactory->getTime();
        $link = $this->appUrl();

        $periods = [
            ['1', $this->l10n->t('Today'), $now - self::DAY],
            ['2', $this->l10n->t('This week'), $now - self::WEEK],
            ['3', $this->l10n->t('All time'), null],
        ];
        $items = [];
        foreach ($periods as [$sinceId, $title, $from]) {
            $rows = $this->usageStatMapper->sumForCost($userId, $from);
            $tokens = 0;
            foreach ($rows as $row) {
                $tokens += $row['input_tokens'] + $row['output_tokens'];
            }
            $items[] = new WidgetItem(
                $title,
                $this->subtitle($tokens, $this->usageCost->estimate($rows)),
                $link,
                $this->getIconUrl(),
                $sinceId,
            );
        }

        return new WidgetItems($items, $this->l10n->t('No usage recorded yet'));
    }

    /**
     * "1,234 tokens · ≈ 0,42 €", with one amount per currency ("≈ 0,42 € + $1.10")
     * since prices are never converted, a note when some tokens had no price,
     * and just the token count when none had one.
     */
    private function subtitle(int $tokens, CostEstimate $cost): string {
        $count = $this->l10n->n('%n token', '%n tokens', $tokens);
        if (!$cost->hasCost()) {
            return $count;
        }
        $amounts = [];
        foreach ($cost->costs as $currency => $amount) {
            $amounts[] = $this->money->format($amount, (string)$currency, $this->l10n->getLocaleCode());
        }
        $money = implode(' + ', $amounts);
        return $cost->isPartial()
            // TRANSLATORS: %1$s is a token count, %2$s an estimated cost such as "0,42 €"
            ? $this->l10n->t('%1$s · ≈ %2$s (some models unpriced)', [$count, $money])
            // TRANSLATORS: %1$s is a token count, %2$s an estimated cost such as "0,42 €"
            : $this->l10n->t('%1$s · ≈ %2$s', [$count, $money]);
    }

    /** @return list<WidgetButton> */
    public function getWidgetButtons(string $userId): array {
        $settings = $this->urlGenerator->linkToRouteAbsolute('settings.PersonalSettings.index', ['section' => self::APP_ID]);
        return [
            new WidgetButton(WidgetButton::TYPE_MORE, $settings . '#usage', $this->l10n->t('Export usage')),
        ];
    }
}
