<?php

namespace Icinga\Module\Appclusters\Widget;

use ipl\Html\Attributes;
use ipl\Html\BaseHtmlElement;
use ipl\Html\HtmlElement;
use ipl\Html\Text;
use ipl\I18n\Translation;
use ipl\Web\Url;
use ipl\Web\Widget\Icon;
use ipl\Web\Widget\Link;

/**
 * Native IPL widget rendering one member host inside the Cluster Detail view,
 * including Icinga DB drilldowns, service summary, problem services, and sibling App IDs.
 */
class HostRow extends BaseHtmlElement
{
    use Translation;

    protected $tag = 'div';

    /** @var array<string, mixed> */
    private $host;

    /** @var bool */
    private $includeServices;

    /**
     * @param array<string, mixed> $host
     */
    public function __construct(array $host, bool $includeServices = true)
    {
        $this->host = $host;
        $this->includeServices = $includeServices;
    }

    protected function assemble(): void
    {
        $effStatus = self::safeStatus((string) ($this->host['effective_status'] ?? 'pending'));
        $hostName = (string) ($this->host['name'] ?? '');
        $displayName = (string) ($this->host['display_name'] ?? $hostName);
        $address = (string) ($this->host['address'] ?? '');
        $stateLabel = (string) ($this->host['state_label'] ?? 'PENDING');
        $output = trim((string) ($this->host['output'] ?? ''));
        $otherAppIds = $this->host['other_appids'] ?? [];
        $services = $this->host['services'] ?? [];

        $this->getAttributes()->add('class', ['ac-host-row', 'ac-status-' . $effStatus]);

        // Top line: host name + state & handling badges + address
        $topLine = new HtmlElement('div', Attributes::create(['class' => 'ac-host-row-top']));

        $nameWrap = new HtmlElement(
            'div',
            Attributes::create(['class' => 'ac-host-row-identity']),
            new HtmlElement('span', Attributes::create(['class' => 'ac-dot ac-dot-' . $effStatus])),
            new Link(
                Text::create($displayName),
                Url::fromPath('icingadb/host', ['name' => $hostName]),
                [
                    'class'            => 'ac-host-row-name',
                    'data-base-target' => '_next',
                ]
            )
        );

        if ($address !== '') {
            $nameWrap->addHtml(new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-host-row-addr']),
                Text::create($address)
            ));
        }

        $badges = new HtmlElement('div', Attributes::create(['class' => 'ac-host-row-badges']));
        $badges->addHtml(new HtmlElement(
            'span',
            Attributes::create(['class' => 'ac-badge ac-badge-' . self::hostStateTone((string) ($this->host['host_state'] ?? 'pending'))]),
            Text::create($stateLabel)
        ));

        if (! empty($this->host['is_overdue'])) {
            $badges->addHtml(new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-mini-tag ac-mini-critical']),
                Text::create('OVERDUE')
            ));
        }
        if (! empty($this->host['is_acknowledged'])) {
            $badges->addHtml(new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-mini-tag ac-mini-info']),
                new Icon('check'),
                Text::create(' ACK')
            ));
        }
        if (! empty($this->host['in_downtime'])) {
            $badges->addHtml(new HtmlElement(
                'span',
                Attributes::create(['class' => 'ac-mini-tag ac-mini-info']),
                new Icon('plug'),
                Text::create(' DOWNTIME')
            ));
        }

        $topLine->addHtml($nameWrap, $badges);
        $this->addHtml($topLine);

        // Output line
        if ($output !== '') {
            $this->addHtml(new HtmlElement(
                'div',
                Attributes::create(['class' => 'ac-host-row-output']),
                Text::create($output)
            ));
        }

        // Meta line: services summary + sibling App IDs
        $metaLine = new HtmlElement('div', Attributes::create(['class' => 'ac-host-row-meta']));

        if ($this->includeServices && (int) ($services['total'] ?? 0) > 0) {
            $svcLink = new Link(
                [
                    new Icon('cogs'),
                    Text::create(sprintf(
                        $this->translate(' %d services (%d OK, %d WARN, %d CRIT, %d UNK)'),
                        (int) ($services['total'] ?? 0),
                        (int) ($services['ok'] ?? 0),
                        (int) ($services['warning'] ?? 0),
                        (int) ($services['critical'] ?? 0),
                        (int) ($services['unknown'] ?? 0)
                    )),
                ],
                Url::fromPath('icingadb/services', ['host.name' => $hostName]),
                [
                    'class'            => 'ac-host-svc-link',
                    'data-base-target' => '_next',
                ]
            );
            $metaLine->addHtml($svcLink);
        }

        if (! empty($otherAppIds)) {
            $alsoWrap = new HtmlElement(
                'div',
                Attributes::create(['class' => 'ac-host-other-apps']),
                new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-related-label']),
                    new Icon('project-diagram'),
                    Text::create(' ' . $this->translate('Also in:'))
                )
            );

            foreach ($otherAppIds as $otherId) {
                $alsoWrap->addHtml(new Link(
                    Text::create((string) $otherId),
                    Url::fromPath('appclusters/cluster', ['id' => (string) $otherId]),
                    [
                        'class'            => 'ac-related-chip',
                        'data-base-target' => '_self',
                    ]
                ));
            }
            $metaLine->addHtml($alsoWrap);
        }

        if (! $metaLine->isEmpty()) {
            $this->addHtml($metaLine);
        }

        // Inline problem services (if any)
        $problemServices = $services['problem_services'] ?? [];
        if ($this->includeServices && ! empty($problemServices)) {
            $probList = new HtmlElement('ul', Attributes::create(['class' => 'ac-problem-services']));
            foreach ($problemServices as $svc) {
                $svcState = self::safeServiceState((string) ($svc['state'] ?? 'unknown'));
                $svcName = (string) ($svc['name'] ?? '');
                $svcDisplay = (string) ($svc['display_name'] ?? $svcName);
                $svcOutput = trim((string) ($svc['output'] ?? ''));

                $li = new HtmlElement('li', Attributes::create(['class' => 'ac-problem-service-item']));
                $li->addHtml(new HtmlElement(
                    'span',
                    Attributes::create(['class' => 'ac-state-pill ac-pill-' . $svcState]),
                    Text::create(strtoupper($svcState))
                ));
                $li->addHtml(new Link(
                    Text::create($svcDisplay),
                    Url::fromPath('icingadb/service', ['name' => $svcName, 'host.name' => $hostName]),
                    [
                        'class'            => 'ac-problem-service-name',
                        'data-base-target' => '_next',
                    ]
                ));
                if ($svcOutput !== '') {
                    $li->addHtml(new HtmlElement(
                        'span',
                        Attributes::create(['class' => 'ac-problem-service-output']),
                        Text::create($svcOutput)
                    ));
                }
                $probList->addHtml($li);
            }
            $this->addHtml($probList);
        }
    }

    private static function safeStatus(string $status): string
    {
        return in_array($status, ['ok', 'warning', 'critical', 'pending'], true) ? $status : 'pending';
    }

    private static function hostStateTone(string $hostState): string
    {
        if ($hostState === 'up') {
            return 'ok';
        }
        if ($hostState === 'down') {
            return 'critical';
        }
        if ($hostState === 'unreachable') {
            return 'warning';
        }

        return 'pending';
    }

    private static function safeServiceState(string $state): string
    {
        return in_array($state, ['ok', 'warning', 'critical', 'unknown', 'pending'], true) ? $state : 'unknown';
    }
}
