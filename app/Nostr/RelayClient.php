<?php

declare(strict_types=1);

namespace App\Nostr;

use App\Core\App;
use App\Core\Logger;
use swentel\nostr\Event\Event;
use swentel\nostr\Event\EventMessage;
use swentel\nostr\Filter\Filter;
use swentel\nostr\Message\RequestMessage;
use swentel\nostr\Relay\Relay;
use swentel\nostr\Relay\RelaySet;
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

    public function __construct(array $publishRelays, array $fetchRelays, int $fetchLimit = 50)
    {
        $this->publishRelays = $publishRelays;
        $this->fetchRelays = $fetchRelays;
        $this->fetchLimit = $fetchLimit;
        $this->log = App::instance()->log;
    }

    /**
     * イベントを複数リレーに公開。OKレスポンスを持つリレー数を返す。
     */
    public function publish(Event $event): int
    {
        $message = new EventMessage($event);
        $payload = $message->generate();

        $relays = [];
        foreach ($this->publishRelays as $url) {
            $relays[] = new Relay($url);
        }
        $relaySet = new RelaySet();
        $relaySet->setRelays($relays);
        $relaySet->setMessage($message);

        try {
            $result = $relaySet->send();
        } catch (\Throwable $e) {
            $this->log->nostr('Publish error: '.$e->getMessage());
            return 0;
        }

        $ok = 0;
        if (is_array($result)) {
            foreach ($result as $url => $responses) {
                foreach ((array) $responses as $resp) {
                    if (is_array($resp) && isset($resp[0]) && $resp[0] === 'OK') {
                        $ok++;
                        break;
                    }
                }
            }
        }
        $this->log->nostr(sprintf('Published event %s to %d/%d relays', $event->getId(), $ok, count($this->publishRelays)));
        return $ok;
    }

    /**
     * フィルタでイベントを取得。取得したイベント配列を返す。
     * 複数リレーを順に試し、最初に成功したものを返す。
     */
    public function fetch(array $filterOptions): array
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

        $events = [];
        foreach ($this->fetchRelays as $url) {
            try {
                $relay = new Relay($url);
                $relay->setMessage($requestMessage);
                $request = new Request($relay, $requestMessage);
                $response = $request->send();
                if (!is_array($response)) {
                    continue;
                }
                foreach ($response as $relayUrl => $relayResponses) {
                    foreach ((array) $relayResponses as $msg) {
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
                if (!empty($events)) {
                    break;
                }
            } catch (\Throwable $e) {
                $this->log->nostr('Fetch error from '.$url.': '.$e->getMessage());
                continue;
            }
        }
        $this->log->nostr(sprintf('Fetched %d events', count($events)));
        return array_values($events);
    }
}
