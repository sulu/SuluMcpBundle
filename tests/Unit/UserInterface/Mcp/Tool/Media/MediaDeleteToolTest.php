<?php

declare(strict_types=1);

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Sulu\Mcp\Tests\Unit\UserInterface\Mcp\Tool\Media;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Sulu\Bundle\MediaBundle\Entity\Collection;
use Sulu\Bundle\MediaBundle\Entity\CollectionType;
use Sulu\Bundle\MediaBundle\Entity\Media as MediaEntity;
use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Bundle\MediaBundle\Media\Manager\MediaManagerInterface;
use Sulu\Bundle\ReferenceBundle\Domain\Repository\ReferenceRepositoryInterface;
use Sulu\Component\Media\SystemCollections\SystemCollectionManagerInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Mcp\Domain\Security\DangerousTool;
use Sulu\Mcp\Tests\Unit\Fixture\FakeToolPermissionChecker;
use Sulu\Mcp\UserInterface\Mcp\Tool\Media\MediaDeleteTool;

#[CoversClass(MediaDeleteTool::class)]
final class MediaDeleteToolTest extends TestCase
{
    use ProphecyTrait;

    /** @var ObjectProphecy<MediaManagerInterface> */
    private ObjectProphecy $mediaManager;

    /** @var ObjectProphecy<ReferenceRepositoryInterface> */
    private ObjectProphecy $referenceRepository;

    private FakeToolPermissionChecker $permissionChecker;
    private MediaDeleteTool $tool;

    protected function setUp(): void
    {
        $this->mediaManager = $this->prophesize(MediaManagerInterface::class);
        $this->referenceRepository = $this->prophesize(ReferenceRepositoryInterface::class);
        $this->referenceRepository->findFlatBy(Argument::cetera())->willReturn([]);
        $this->permissionChecker = FakeToolPermissionChecker::grantingAll();

        $this->tool = new MediaDeleteTool($this->mediaManager->reveal(), $this->permissionChecker, $this->referenceRepository->reveal());
    }

    /**
     * Collection has no public id setter (Doctrine sets it on persist), so it stays a Prophecy double.
     *
     * @param non-empty-string|null $typeKey
     */
    private function storedMedia(int $collectionId, ?string $typeKey = null): MediaEntity
    {
        $collectionType = new CollectionType();
        $collectionType->setKey($typeKey);

        /** @var ObjectProphecy<Collection> $collection */
        $collection = $this->prophesize(Collection::class);
        $collection->getId()->willReturn($collectionId);
        $collection->getType()->willReturn($collectionType);

        $media = new MediaEntity();
        $media->setCollection($collection->reveal());

        return $media;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $references resourceKey, resourceId, title
     */
    private function referencedBy(array $references): void
    {
        $this->referenceRepository
            ->findFlatBy(
                ['resourceKey' => 'media', 'resourceId' => '42'],
                [],
                ['referenceResourceKey', 'referenceResourceId', 'referenceTitle'],
                true,
            )
            ->willReturn(\array_map(
                static fn (array $reference): array => [
                    'referenceResourceKey' => $reference[0],
                    'referenceResourceId' => $reference[1],
                    'referenceTitle' => $reference[2],
                ],
                $references,
            ));
    }

    public function testDeletesAnUnreferencedMedia(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->mediaManager->delete(42, true)->shouldBeCalledOnce();

        $result = $this->tool->deleteMedia(42);

        self::assertSame([
            'success' => true,
            'id' => 42,
            'resourceKey' => 'media',
            'deleted' => true,
        ], $result);
    }

    public function testChecksViewAndDeleteOnTheCollectionOfTheMedia(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->mediaManager->delete(Argument::cetera())->willReturn(null);

        $this->tool->deleteMedia(42);

        self::assertSame([[
            'context' => 'sulu.media.collections',
            'permissions' => [PermissionTypes::VIEW, PermissionTypes::DELETE],
            'locale' => null,
            'objectType' => Collection::class,
            'objectId' => 9,
        ]], $this->permissionChecker->calls());
    }

    public function testAlsoChecksTheSystemCollectionPermission(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(1, SystemCollectionManagerInterface::COLLECTION_TYPE));
        $this->mediaManager->delete(Argument::cetera())->willReturn(null);

        $this->tool->deleteMedia(42);

        self::assertSame(
            [
                ['sulu.media.system_collections', PermissionTypes::VIEW],
                ['sulu.media.collections', PermissionTypes::VIEW],
                ['sulu.media.collections', PermissionTypes::DELETE],
            ],
            $this->permissionChecker->checkedPairs(),
        );
    }

    public function testThrowsToolCallExceptionWhenPermissionDenied(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->permissionChecker->denyAll();

        $this->mediaManager->delete(Argument::cetera())->shouldNotBeCalled();

        $this->expectException(ToolCallException::class);

        $this->tool->deleteMedia(42);
    }

    public function testRefusesAReferencedMediaAndListsEachResourceOnce(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->referencedBy([
            ['pages', 'page-uuid', 'Homepage'],
            ['pages', 'page-uuid', 'Homepage'],
            ['snippets', 'snippet-uuid', 'Footer'],
        ]);

        $this->mediaManager->delete(Argument::cetera())->shouldNotBeCalled();

        $result = $this->tool->deleteMedia(42);

        self::assertSame('Media 42 is still used by 2 resource(s), so it was not deleted.', $result['error'] ?? null);
        self::assertSame([
            ['resourceKey' => 'pages', 'id' => 'page-uuid', 'title' => 'Homepage'],
            ['resourceKey' => 'snippets', 'id' => 'snippet-uuid', 'title' => 'Footer'],
        ], $result['referencingResources'] ?? null);
        self::assertSame(2, $result['referencingResourcesCount'] ?? null);
        self::assertStringContainsString('force=true', $result['hint'] ?? '');
    }

    public function testListsAtMostTwentyReferencesButCountsAll(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->referencedBy(\array_map(
            static fn (int $index): array => ['pages', 'page-' . $index, 'Page ' . $index],
            \range(1, 25),
        ));

        $result = $this->tool->deleteMedia(42);

        self::assertCount(20, $result['referencingResources'] ?? []);
        self::assertSame(25, $result['referencingResourcesCount'] ?? null);
    }

    public function testForceDeletesAReferencedMediaWithoutLookingUpTheReferences(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->referenceRepository->findFlatBy(Argument::cetera())->shouldNotBeCalled();
        $this->mediaManager->delete(42, true)->shouldBeCalledOnce();

        $result = $this->tool->deleteMedia(42, force: true);

        self::assertTrue($result['success'] ?? false);
    }

    public function testDeletesWithoutAReferenceIndex(): void
    {
        $tool = new MediaDeleteTool($this->mediaManager->reveal(), $this->permissionChecker);

        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->mediaManager->delete(42, true)->shouldBeCalledOnce();

        $result = $tool->deleteMedia(42);

        self::assertTrue($result['success'] ?? false);
    }

    public function testReportsAnUnknownMediaWithoutCheckingPermissions(): void
    {
        $this->mediaManager->getEntityById(42)->willThrow(new MediaNotFoundException(42));
        $this->mediaManager->delete(Argument::cetera())->shouldNotBeCalled();

        $result = $this->tool->deleteMedia(42);

        self::assertSame('Media 42 not found.', $result['error'] ?? null);
        self::assertStringContainsString('sulu_media_list', $result['hint'] ?? '');
        self::assertSame([], $this->permissionChecker->calls());
    }

    public function testReturnsHintWhenTheDeletionFails(): void
    {
        $this->mediaManager->getEntityById(42)->willReturn($this->storedMedia(9));
        $this->mediaManager->delete(42, true)->willThrow(new \RuntimeException('Storage unavailable'));

        $result = $this->tool->deleteMedia(42);

        self::assertSame('Failed to delete media 42: Storage unavailable', $result['error'] ?? null);
        self::assertStringContainsString('sulu_media_list', $result['hint'] ?? '');
    }

    public function testIsAnMcpToolGatedBehindTheDeleteCategory(): void
    {
        $reflection = new \ReflectionMethod(MediaDeleteTool::class, 'deleteMedia');

        $tools = $reflection->getAttributes(McpTool::class);
        self::assertCount(1, $tools);
        self::assertSame('sulu_media_delete', $tools[0]->newInstance()->name);

        $gates = $reflection->getAttributes(DangerousTool::class);
        self::assertCount(1, $gates);
        self::assertSame('delete', $gates[0]->newInstance()->category);
    }
}
