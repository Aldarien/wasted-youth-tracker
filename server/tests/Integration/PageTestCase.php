<?php

namespace Zieren\WYT\Tests\Integration;

use DateTimeImmutable;
use Zieren\WYT\Application\Service\Contract\ClassManagementServiceInterface;
use Zieren\WYT\Application\Service\Contract\LimitManagementServiceInterface;
use Zieren\WYT\Domain\Alert\Alert;
use Zieren\WYT\Domain\Alert\AlertType;
use Zieren\WYT\Domain\Entity\ActivityRecord;
use Zieren\WYT\Domain\Entity\Device;
use Zieren\WYT\Domain\Repository\AlertRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceAccountRepositoryInterface;
use Zieren\WYT\Domain\Repository\DeviceRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;
use Zieren\WYT\Infrastructure\Persistence\PdoActivityRepository;

/**
 * The console pages and the parent API on one app: a signed-in session parent for the pages, the read
 * token of ParentApiTestCase for the API, and the one rich fixture the characterization and parity
 * tests of step 5 share. The clock is frozen at today's noon before any service is resolved.
 */
abstract class PageTestCase extends ParentApiTestCase
{
    protected int $parentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parentId = (int) $this->createParent('mum')->id;
        $this->session->login($this->parentId);
    }

    /** The body of a page that answers 200. */
    protected function page(string $path): string
    {
        $response = $this->request($this->app, 'GET', $path);
        $this->assertSame(200, $response->getStatusCode(), $path);
        return (string) $response->getBody();
    }

    /**
     * What a reader sees: no tags, entities decoded, runs of white space as one blank. Cells, items, headings,
     * paragraphs and blocks are apart even where the markup has no white space between them.
     */
    protected static function text(string $html): string
    {
        $html = (string) preg_replace('~<(script|style)\b.*?</\1>~si', ' ', $html);
        $html = (string) preg_replace('~</?(td|th|tr|li|p|h[1-6]|div|section|table|br)\b[^>]*>~i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** The hours and minutes of report-body.twig: "15 min", "1 h 2 min". */
    protected static function hm(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        return $minutes >= 60 ? intdiv($minutes, 60) . ' h ' . $minutes % 60 . ' min' : $minutes . ' min';
    }

    /**
     * Two children, everything the console shows, all of it at fixed offsets from today's noon.
     *
     * ana is live, has a Games limit (10 min a day, locked) next to her Total (120 min), a client error,
     * three unsorted apps and one Games activity; ben has a Total and a Play limit, is offline and has three
     * unsorted apps of his own. Two Windows accounts: one of ana's, one nobody has decided on.
     *
     * @return array{
     *     noon: DateTimeImmutable, now: int, anaTotal: int, benTotal: int, games: int, play: int,
     *     gamesClass: int, videoClass: int, device: int, guest: int, anaAccount: int
     * }
     */
    protected function richConsole(): array
    {
        $noon = $this->freezeAtNoon();
        $now = $noon->getTimestamp();
        $this->addChild('ana');
        $this->addChild('ben');

        $users = $this->service(UserRepositoryInterface::class);
        $limits = $this->service(LimitManagementServiceInterface::class);
        $anaTotal = (int) $users->findById('ana')?->totalLimitId;
        $benTotal = (int) $users->findById('ben')?->totalLimitId;
        $limits->setLimitConfig('ana', $anaTotal, 'minutes_day', '120');
        $games = $limits->addLimit('ana', 'Games');
        $limits->setLimitConfig('ana', $games, 'minutes_day', '10');
        $limits->setLimitConfig('ana', $games, 'locked', '1');
        $play = $limits->addLimit('ben', 'Play');
        $users->updateLastError('ana', 'Ana broke');

        $classes = $this->service(ClassManagementServiceInterface::class);
        $gamesClass = $classes->addClass('Games');
        $videoClass = $classes->addClass('Video');
        $this->service(ClassLimitMappingRepositoryInterface::class)->addMapping($gamesClass, $games);

        $device = (int) $this->service(DeviceRepositoryInterface::class)->add(new Device(null, 'Study PC', null, null, 1))->id;
        $accounts = $this->service(DeviceAccountRepositoryInterface::class);
        $anaAccount = (int) $accounts->recordSighting($device, 'S-1-5-21-2', 'ana-pc', $now)->id;
        $accounts->assign($anaAccount, 'ana');
        $guest = (int) $accounts->recordSighting($device, 'S-1-5-21-1', 'guest', $now)->id;

        $save = fn (string $user, int $from, int $to, int $class, string $title, ?string $site = null, ?int $deviceId = null) =>
            (new PdoActivityRepository($this->connection))->save(new ActivityRecord($user, $from, $from, $to, $class, $title, $site, $deviceId));
        $save('ana', $now - 9000, $now - 5280, $gamesClass, 'Level 7 - Minecraft', 'minecraft.example'); // 3720 s
        $save('ana', $now - 2000, $now - 1900, 1, 'Notes - Editor'); //                                      100 s
        $save('ana', $now - 1000, $now - 800, 1, 'Cats - Browser', 'video.example'); //                      200 s
        $save('ana', $now - 780, $now - 5, 1, 'Level 1 - Blockcraft', 'blockcraft.example', $device); //     775 s, live
        $save('ben', $now - 1700, $now - 1590, 1, 'Chat - Room'); //                                         110 s
        $save('ben', $now - 1500, $now - 1380, 1, 'Mail - Inbox'); //                                        120 s
        $save('ben', $now - 1300, $now - 1140, 1, 'Video - Tube'); //                                        160 s, offline

        return [
            'noon' => $noon, 'now' => $now, 'anaTotal' => $anaTotal, 'benTotal' => $benTotal, 'games' => $games,
            'play' => $play, 'gamesClass' => $gamesClass, 'videoClass' => $videoClass, 'device' => $device,
            'guest' => $guest, 'anaAccount' => $anaAccount,
        ];
    }

    /**
     * One open alert of every type, the oldest first raised; the newest is the time request.
     *
     * @return list<Alert> as the repository lists them: newest first
     */
    protected function raiseAlerts(int $now): array
    {
        $alerts = $this->service(AlertRepositoryInterface::class);
        $messages = [
            AlertType::LimitReached->value => 'ana used up the time budget Games today.',
            AlertType::DeviceOffline->value => 'Study PC has been silent for 60 minutes.',
            AlertType::UnclassifiedSpike->value => 'ben spent 45 minutes on windows no activity matches.',
            AlertType::TimeRequest->value => 'ana asks for more time',
        ];
        $age = 400;
        foreach (AlertType::cases() as $type) {
            $alerts->raise(new Alert(null, $type, 'k:' . $type->value, $messages[$type->value], $now - $age));
            $age -= 100;
        }
        return $alerts->unacknowledged();
    }
}
