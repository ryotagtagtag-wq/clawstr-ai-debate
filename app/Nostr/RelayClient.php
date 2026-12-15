<?php

declare(strict_types=1);

namespace App\Nostr;

use App\Core\App;
use App\Core\Logger;
use swentel\nostr\Event\Event;
use swentel\nostr\Message\EventMessage;
use swentel\nostr\Filter\Filter;
use swentel\nostr\Message\RequestMessage;
use swentel\nostr\Relay\Relay;
use swentel\nostr\Relay\RelaySet;
use swentel\nostr\RelayResponse\RelayResponse;
use swentel\nostr\Request\Request;
use swentel\nostr\Subscription\Subscription;

/**
 * Nostr Relay 通信クライアント。
 * イベントの公開（複数リレー）と、フィルタによるイベント取得を行う。
 * 取得範囲は接続リレーの配信範囲に限定され、Nostrネットワーク全体を網羅するわけではない。
 */
class RelayClient
{
    private array $publishRelays;
    private array $fetchRelays;
    private Logger $log;
    private int $fetchLimit;
    private int $fetchTimeoutSec;
    private int $fetchMaxRetries;
    private int $fetchRetryDelay;

    public function __construct(array $publishRelays, array $fetchRelays, int $fetchLimit = 50, int $fetchTimeoutSec = 20, int $fetchMaxRetries = 2, int $fetchRetryDelay = 3)
    {
        $this->publishRelays = $publishRelays;
        $this->fetchRelays = $fetchRelays;
        $this->fetchLimit = $fetchLimit;
        $this->fetchTimeoutSec = $fetchTimeoutSec;
        $this->fetchMaxRetries = $fetchMaxRetries;
        $this->fetchRetryDelay = $fetchRetryDelay;
        $this->log = App::instance()->log;
    }

    /**
     * イベントを複数リレーに公開。OKレスポンスを持つリレー数を返す。
     */
    public function publish(Event $event): int
    {
        $message = new EventMessage($event);

        if (App::instance()->config->get('system.debug')) {
            App::instance()->log->debug('Nostr publish request: eventId='.$event->getId().' kind='.$event->getKind().' relays='.count($this->publishRelays));
        }

        $ok = 0;
        foreach ($this->publishRelays as $relayUrl) {
            try {
                $relay = new Relay($relayUrl);
                $relay->setMessage($message);
                $result = $relay->send();

                if (App::instance()->config->get('system.debug')) {
                    $resultStr = $result instanceof RelayResponse
                        ? sprintf('type=%s isSuccess=%s message=%s', $result->type, $result->isSuccess() ? 'true' : 'false', $result->message)
                        : print_r($result, true);
                    App::instance()->log->debug('Nostr publish result: url='.$relayUrl.' result='.$resultStr);
                }

                if ($this->isPublishOk($result)) {
                    $ok++;
                }
            } catch (\Throwable $e) {
                $this->log->nostr('Publish error to '.$relayUrl.': '.$e->getMessage());
            }
        }

        $this->log->nostr(sprintf('Published event %s to %d/%d relays', $event->getId(), $ok, count($this->publishRelays)));
        if (App::instance()->config->get('system.debug')) {
            App::instance()->log->debug('Nostr publish result: eventId='.$event->getId().' okRelays='.$ok.' totalRelays='.count($this->publishRelays));
        }
        return $ok;
    }

    /**
     * Check if a relay publish result indicates success.
     * Handles various response formats from nostr-php Relay::send().
     */
    private function isPublishOk($result): bool
    {
        if ($result instanceof RelayResponse) {
            return $result->isSuccess();
        }
        if (is_array($result)) {
            foreach ($result as $item) {
                if ($item instanceof RelayResponse) {
                    if ($item->isSuccess()) {
                        return true;
                    }
                } elseif (is_array($item) && isset($item[0]) && $item[0] === 'OK') {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * フィルタでイベントを取得。取得したイベント配列を返す。
     * 複数リレーを順に試し、最初に成功したものを返す。
     */
    public function fetch(array $filterOptions): array
    {
        foreach ($this->fetchRelays as $url) {
            $result = $this->fetchFromRelay($url, $filterOptions);
            if ($result['ok'] && !empty($result['events'])) {
                return $result['events'];
            }
        }
        return [];
    }

    /**
     * 単一リレーからイベントを取得。再試行・タイムアウト・切断を制御。
     * 返り値: ['ok' => bool, 'events' => array, 'error' => string|null]
     */
    public function fetchFromRelay(string $relayUrl, array $filterOptions): array
    {
        $filter = new Filter();
        if (!empty($filterOptions['kinds'])) {
            $filter->setKinds($filterOptions['kinds']);
        }
        if (!empty($filterOptions['authors'])) {
            $filter->setAuthors($filterOptions['authors']);
        }
        if (!empty($filterOptions['ids'])) {
            $filter->setIds($filterOptions['ids']);
        }
        if (!empty($filterOptions['since'])) {
            $filter->setSince((int) $filterOptions['since']);
        }
        if (!empty($filterOptions['until'])) {
            $filter->setUntil((int) $filterOptions['until']);
        }
        if (!empty($filterOptions['limit'])) {
            $filter->setLimit((int) $filterOptions['limit']);
        } else {
            $filter->setLimit($this->fetchLimit);
        }
        if (!empty($filterOptions['tags'])) {
            foreach ($filterOptions['tags'] as $name => $value) {
                $filter->setTag($name, $value);
            }
        }

        $subscription = new Subscription();
        $requestMessage = new RequestMessage($subscription->getId(), [$filter]);

        if (App::instance()->config->get('system.debug')) {
            App::instance()->log->debug('Nostr fetch request: relay='.$relayUrl.' filter='.json_encode($filterOptions, JSON_UNESCAPED_UNICODE));
        }

        $lastError = '';
        for ($attempt = 1; $attempt <= $this->fetchMaxRetries; $attempt++) {
            $relay = null;
            try {
                $relay = new Relay($relayUrl);
                $relay->setMessage($requestMessage);
                $request = new Request($relay, $requestMessage);
                $request->setTimeout((float) $this->fetchTimeoutSec);
                $response = $request->send();

                // リレー接続を明示的に切断しリソースを解放
                if ($relay !== null && $relay->isConnected()) {
                    $relay->disconnect();
                }

                $events = [];
                if (is_array($response) && isset($response[$relayUrl])) {
                    foreach ((array) $response[$relayUrl] as $msg) {
                        if (!is_array($msg) || !isset($msg[0]) || $msg[0] !== 'EVENT') {
                            continue;
                        }
                        $eventData = $msg[2] ?? null;
                        if (!is_array($eventData)) {
                            continue;
                        }
                        $eventId = $eventData['id'] ?? null;
                        if ($eventId && !isset($events[$eventId])) {
                            $events[$eventId] = $eventData;
                        }
                    }
                }
                $this->log->nostr(sprintf('Fetched %d events from %s', count($events), $relayUrl));
                return ['ok' => true, 'events' => array_values($events), 'error' => null];
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $this->log->nostr(sprintf('Fetch error from %s (attempt %d/%d): %s', $relayUrl, $attempt, $this->fetchMaxRetries, $lastError));
                if ($relay !== null && $relay->isConnected()) {
                    @$relay->disconnect();
                }
                if ($attempt < $this->fetchMaxRetries) {
                    sleep((int) $this->fetchRetryDelay);
                }
            }
        }
        return ['ok' => false, 'events' => [], 'error' => $lastError];
    }

    public function getFetchTimeoutSec(): int
    {
        return $this->fetchTimeoutSec;
    }

    public function getFetchMaxRetries(): int
    {
        return $this->fetchMaxRetries;
    }

    public function getFetchRetryDelay(): int
    {
        return $this->fetchRetryDelay;
    }
}
