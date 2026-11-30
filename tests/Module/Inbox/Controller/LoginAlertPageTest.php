<?php

declare(strict_types=1);

namespace App\Tests\Module\Inbox\Controller;

use App\Module\Inbox\Entity\InboxItem;
use App\Module\Inbox\Entity\InboxItemState;
use App\Module\Inbox\Service\AccountLoginReconciler;
use App\Module\Project\Entity\Project;
use App\Tests\Module\Inbox\AccountLoginScenario;
use App\Tests\Module\Inbox\InboxFixtures;
use App\Tests\Module\Inbox\InboxScenario;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/** The login alert of a bridge account on the inbox page: its message, its links and its dismiss. */
final class LoginAlertPageTest extends WebTestCase
{
    use AccountLoginScenario;
    use InboxFixtures;
    use InboxScenario;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Project $project;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set('clock', new MockClock(self::NOW));
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $owner = $this->signedUpUser($em, 'inbox-login-alert');
        $this->project = $this->project($em, $owner, 'login-alert');
        $em->flush();
        $this->setInboxFlag(true);
        $this->loginBridge($em, $this->project);
        $this->client->loginUser($owner);
    }

    public function test_an_alert_with_no_card_shows_its_message_and_only_a_dismiss(): void
    {
        $item = $this->openAlert();

        $thread = $this->thread($item);

        self::assertStringContainsString('run loupe bridge accounts and follow its fix line', $thread->filter('.lp-inbox-item__body')->text());
        self::assertStringContainsString('No card waits for this account yet.', $thread->filter('.lp-inbox-item__body')->text());
        self::assertSame('loupe bridge accounts', $thread->filter('.lp-inbox-item__body code')->text());
        self::assertCount(1, $thread->filter('button[data-inbox-action="dismiss"]'));
        self::assertCount(0, $thread->filter('[data-inbox-action]:not([data-inbox-action="dismiss"])'));
    }

    public function test_an_alert_with_a_card_offers_open_and_dismiss_and_the_owner_can_dismiss_it(): void
    {
        $card = $this->card($this->em, $this->project, 12);
        $this->em->flush();
        $this->waitingRequest($this->em, $card);
        $item = $this->openAlert();

        $thread = $this->thread($item);

        self::assertStringContainsString('Card 12: Ship it', $thread->filter('.lp-inbox-item__body')->text());
        $actions = $thread->filter('[data-inbox-action]')->each(static fn (Crawler $action): ?string => $action->attr('data-inbox-action'));
        sort($actions);
        self::assertSame(['dismiss', 'open'], $actions);
        self::assertStringEndsWith('/cards/'.$card->id, (string) $thread->filter('[data-inbox-action="open"]')->attr('href'));

        $this->client->submit($thread->filter('button[data-inbox-action="dismiss"]')->form());

        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame(InboxItemState::Declined, $this->em->find(InboxItem::class, $item->id)?->state);
        self::assertNull($this->loginEpisodes()[0]->endedAt);
    }

    private function openAlert(): InboxItem
    {
        $reconciler = static::getContainer()->get(AccountLoginReconciler::class);
        self::assertInstanceOf(AccountLoginReconciler::class, $reconciler);
        $reconciler->reconcile($this->project);

        return $this->loginEpisodes()[0]->item;
    }

    private function thread(InboxItem $item): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/projects/'.$this->project->id.'/inbox?item='.$item->number);
        self::assertResponseIsSuccessful();
        $thread = $crawler->filter('#inbox-item-'.$item->number);
        self::assertCount(1, $thread);

        return $thread;
    }
}
