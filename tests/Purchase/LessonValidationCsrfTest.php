<?php

namespace App\Tests\Purchase;

use App\Entity\Lesson;
use App\Entity\Purchase;
use App\Entity\User;
use App\Repository\LessonProgressRepository;
use App\Repository\LessonRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class LessonValidationCsrfTest extends WebTestCase
{
    private KernelBrowser $client;
    private User $user;
    private Lesson $lesson;
    private Purchase $purchase;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $lesson = static::getContainer()
            ->get(LessonRepository::class)
            ->findOneBy([]);

        self::assertInstanceOf(Lesson::class, $lesson);
        $this->lesson = $lesson;

        $this->user = new User();
        $this->user
            ->setName('CSRF test user')
            ->setEmail('csrf-' . bin2hex(random_bytes(8)) . '@test.com')
            ->setPassword('not-used')
            ->setIsActive(true);

        $entityManager->persist($this->user);

        $this->purchase = new Purchase();
        $this->purchase
            ->setUser($this->user)
            ->setType(Purchase::TYPE_LESSON)
            ->setLesson($this->lesson)
            ->setPrice($this->lesson->getPrice())
            ->setStatus(Purchase::STATUS_SUCCESS);

        $entityManager->persist($this->purchase);
        $entityManager->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (isset($this->user, $this->lesson, $this->purchase)) {
            $entityManager = static::getContainer()->get(EntityManagerInterface::class);
            if ($entityManager->isOpen()) {
                $user = $entityManager->find(User::class, $this->user->getId());
                $lesson = $entityManager->find(Lesson::class, $this->lesson->getId());

                if ($user && $lesson) {
                    $progress = static::getContainer()
                        ->get(LessonProgressRepository::class)
                        ->findOneProgress($user, $lesson);

                    if ($progress) {
                        $entityManager->remove($progress);
                    }
                }

                $purchase = $entityManager->find(Purchase::class, $this->purchase->getId());
                if ($purchase) {
                    $entityManager->remove($purchase);
                }

                if ($user) {
                    $entityManager->remove($user);
                }

                $entityManager->flush();
            }
        }

        parent::tearDown();
    }

    public function testLessonValidationRequiresValidCsrfToken(): void
    {
        $lessonUrl = '/lesson/' . $this->lesson->getId();
        $validationUrl = $lessonUrl . '/validate';
        $crawler = $this->client->request('GET', $lessonUrl);

        $this->assertResponseIsSuccessful();
        $tokenInput = $crawler->filter('input[name="_token"]');
        self::assertCount(1, $tokenInput);
        $token = $tokenInput->attr('value');
        self::assertNotNull($token);

        $this->client->request('POST', $validationUrl);
        $this->assertResponseStatusCodeSame(403);
        self::assertNull(
            static::getContainer()
                ->get(LessonProgressRepository::class)
                ->findOneProgress($this->user, $this->lesson)
        );

        $this->client->request('POST', $validationUrl, ['_token' => 'invalid-token']);
        $this->assertResponseStatusCodeSame(403);
        self::assertNull(
            static::getContainer()
                ->get(LessonProgressRepository::class)
                ->findOneProgress($this->user, $this->lesson)
        );

        $this->client->request('POST', $validationUrl, ['_token' => ['malformed']]);
        $this->assertResponseStatusCodeSame(400);
        self::assertNull(
            static::getContainer()
                ->get(LessonProgressRepository::class)
                ->findOneProgress($this->user, $this->lesson)
        );

        $this->client->request('POST', $validationUrl, ['_token' => $token]);
        $this->assertResponseRedirects($lessonUrl);

        $progress = static::getContainer()
            ->get(LessonProgressRepository::class)
            ->findOneProgress($this->user, $this->lesson);
        self::assertNotNull($progress);
        self::assertTrue($progress->isValidated());
    }
}
