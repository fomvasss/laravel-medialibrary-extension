<?php

declare(strict_types=1);

namespace Fomvasss\MediaLibraryExtension\Tests\Feature;

use Fomvasss\MediaLibraryExtension\Actions\UploadMediaTemporaryFile;
use Fomvasss\MediaLibraryExtension\MediaManager;
use Fomvasss\MediaLibraryExtension\Tests\Article;
use Fomvasss\MediaLibraryExtension\Tests\PrivateArticle;
use Fomvasss\MediaLibraryExtension\Tests\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class MoveToDiskTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
    }

    public function testAttachedTemporaryUploadMovesToCollectionDiskKeepingId()
    {
        $article = PrivateArticle::create();
        $temporary = $this->temporaryUpload();
        $path = $temporary->getPathRelativeToRoot();
        Storage::disk('public')->assertExists($path);

        $article->mediaManageRefresh(['files' => [['id' => $temporary->id]]]);

        $media = $article->getMedia('files')->sole();
        $this->assertSame($temporary->id, $media->id);
        $this->assertSame('private', $media->disk);
        $this->assertSame('private', $media->conversions_disk);
        Storage::disk('private')->assertExists($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function testCollectionWithoutDiskKeepsUploadWhereItIs()
    {
        $article = Article::create();
        $temporary = $this->temporaryUpload();

        $article->mediaManageRefresh(['files' => [['id' => $temporary->id]]]);

        $this->assertSame('public', $temporary->refresh()->disk);
        Storage::disk('public')->assertExists($temporary->getPathRelativeToRoot());
    }

    public function testMoveToDiskMovesOriginalAndConversionsDirectory()
    {
        $media = Article::create()->addMedia(UploadedFile::fake()->create('doc.txt', 1))->toMediaCollection('files');
        $original = $media->getPathRelativeToRoot();
        Storage::disk('public')->put("{$media->id}/conversions/doc-thumb.jpg", 'thumb');

        app(MediaManager::class)->moveToDisk($media, 'private');

        $this->assertSame('private', $media->fresh()->disk);
        Storage::disk('private')->assertExists([$original, "{$media->id}/conversions/doc-thumb.jpg"]);
        Storage::disk('public')->assertMissing([$original, "{$media->id}/conversions/doc-thumb.jpg"]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function testMoveToSameDiskDoesNothing()
    {
        $media = Article::create()->addMedia(UploadedFile::fake()->create('doc.txt', 1))->toMediaCollection('files');

        app(MediaManager::class)->moveToDisk($media, 'public');

        Storage::disk('public')->assertExists($media->getPathRelativeToRoot());
    }

    private function temporaryUpload(): \Spatie\MediaLibrary\MediaCollections\Models\Media
    {
        return (new UploadMediaTemporaryFile)->handle(['file' => UploadedFile::fake()->create('upload.txt', 1)]);
    }
}
