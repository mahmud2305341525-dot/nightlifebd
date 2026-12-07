<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\User;
use App\Services\IncidentPhotoService;
use Database\Seeders\RoleSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class Phase9Batch3StorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createReportWithPhoto(User $author, string $status = 'pending', bool $isPublic = false): array
    {
        $report = Report::create([
            'user_id' => $author->id,
            'kind' => 'incident',
            'lat' => 23.7937,
            'lng' => 90.4066,
            'category' => 'dark',
            'severity' => 3,
            'body' => 'Dark alley test',
            'incident_time' => now(),
            'status' => $status,
        ]);

        $photo = ReportPhoto::create([
            'report_id' => $report->id,
            'path' => 'photos/sample_full.jpg',
            'thumbnail' => 'thumbs/sample_thumb.jpg',
            'is_public' => $isPublic,
        ]);

        return [$report, $photo];
    }

    public function test_non_local_disk_streams_authorized_photo_without_calling_path(): void
    {
        $author = User::factory()->create();
        $author->assignRole('user');
        $other = User::factory()->create();
        $other->assignRole('user');

        [$report, $photo] = $this->createReportWithPhoto($author, 'pending', false);

        config(['filesystems.disks.report_photos.driver' => 's3']);

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'JPEG_STREAM_BYTES');
        rewind($stream);

        $mockDisk = Mockery::mock(FilesystemAdapter::class);
        $mockDisk->shouldReceive('exists')->with('thumbs/sample_thumb.jpg')->andReturn(true);
        $mockDisk->shouldReceive('mimeType')->with('thumbs/sample_thumb.jpg')->andReturn('image/jpeg');
        $mockDisk->shouldReceive('readStream')->with('thumbs/sample_thumb.jpg')->andReturn($stream);
        $mockDisk->shouldNotReceive('path');

        Storage::shouldReceive('disk')->with(IncidentPhotoService::DISK)->andReturn($mockDisk);

        // Unauthorized user gets 403 before touching storage
        $this->actingAs($other)
            ->get(route('reports.photos.show', ['photo' => $photo->id, 'variant' => 'thumb']))
            ->assertForbidden();

        // Report author receives streamed 200 response with private no-store headers
        $res = $this->actingAs($author)
            ->get(route('reports.photos.show', ['photo' => $photo->id, 'variant' => 'thumb']));

        $res->assertOk();
        $res->assertHeader('Content-Type', 'image/jpeg');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertSame('JPEG_STREAM_BYTES', $res->streamedContent());
    }

    public function test_missing_file_returns_404_and_storage_failure_returns_503(): void
    {
        $author = User::factory()->create();
        $author->assignRole('user');
        [, $photo] = $this->createReportWithPhoto($author, 'pending', false);

        // Missing across report_photos, local, and public -> 404
        Storage::fake('report_photos');
        Storage::fake('local');
        Storage::fake('public');

        $this->actingAs($author)
            ->get(route('reports.photos.show', ['photo' => $photo->id, 'variant' => 'full']))
            ->assertNotFound();

        // Storage exception -> 503 without leaking stack/credentials
        config(['filesystems.disks.report_photos.driver' => 's3']);
        $brokenDisk = Mockery::mock(FilesystemAdapter::class);
        $brokenDisk->shouldReceive('exists')->andThrow(new RuntimeException('S3 endpoint unreachable'));
        Storage::shouldReceive('disk')->with(IncidentPhotoService::DISK)->andReturn($brokenDisk);

        $this->actingAs($author)
            ->get(route('reports.photos.show', ['photo' => $photo->id, 'variant' => 'full']))
            ->assertStatus(503);
    }

    public function test_legacy_local_fallback_and_deletion_cleanup_preserve_compatibility(): void
    {
        Storage::fake('report_photos');
        Storage::fake('local');
        Storage::fake('public');

        $author = User::factory()->create();
        $author->assignRole('user');
        [, $photo] = $this->createReportWithPhoto($author, 'verified', true);

        // Legacy file stored only on 'public' disk still resolves
        $fakeFile = UploadedFile::fake()->image('legacy.jpg', 120, 120);
        $imgBytes = file_get_contents($fakeFile->getPathname());
        Storage::disk('public')->put('thumbs/sample_thumb.jpg', $imgBytes);
        Storage::disk('public')->put('photos/sample_full.jpg', $imgBytes);

        $res = $this->get(route('reports.photos.show', ['photo' => $photo->id, 'variant' => 'thumb']));
        $res->assertOk();
        $this->assertStringContainsString('public', (string) $res->headers->get('Cache-Control'));

        // Deleting ReportPhoto removes legacy files too
        $photo->delete();
        Storage::disk('public')->assertMissing('thumbs/sample_thumb.jpg');
        Storage::disk('public')->assertMissing('photos/sample_full.jpg');
    }
}
