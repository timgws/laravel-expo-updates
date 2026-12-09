<?php

namespace LaravelExpoUpdates\Tests\Feature\Controllers;

use LaravelExpoUpdates\Tests\TestCase;
use LaravelExpoUpdates\Models\Project;
use LaravelExpoUpdates\Models\Manifest;
use LaravelExpoUpdates\Models\Asset;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class UploadControllerTest extends TestCase
{
    protected $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->project = Project::factory()->create(['slug' => 'test-project']);
    }

    /** @test */
    public function it_validates_required_fields()
    {
        $response = $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/test-project/upload', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file', 'runtimeVersion', 'commitHash', 'commitMessage']);
    }

    /** @test */
    public function it_validates_file_type()
    {
        $response = $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/test-project/upload', [
                'file' => UploadedFile::fake()->create('test.txt', 100),
                'runtimeVersion' => '1.0.0',
                'commitHash' => 'abc123',
                'commitMessage' => 'Test commit'
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    /** @test */
    public function it_returns_404_for_nonexistent_project()
    {
        $response = $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/nonexistent/upload', [
                'file' => UploadedFile::fake()->create('test.zip', 100, 'application/zip'),
                'runtimeVersion' => '1.0.0',
                'commitHash' => 'abc123',
                'commitMessage' => 'Test commit'
            ]);

        $response->assertStatus(404);
    }

    /** @test */
    public function it_processes_valid_upload()
    {
        // Create a test zip file with required structure
        $tempBaseDir = storage_path('app/temp');
        if (!is_dir($tempBaseDir)) {
            mkdir($tempBaseDir, 0755, true);
        }
        
        $zipPath = $tempBaseDir . '/test.zip';
        $tempDir = $tempBaseDir . '/extract';
        
        // Clean up any existing directory first
        if (is_dir($tempDir)) {
            $this->removeDirectory($tempDir);
        }
        mkdir($tempDir, 0755, true);

        // Create test files
        file_put_contents($tempDir . '/expoconfig.json', json_encode([
            'version' => '1.0.0',
            'extra' => ['test' => 'value']
        ]));

        foreach (['ios', 'android'] as $platform) {
            mkdir($tempDir . "/$platform/_expo/static/js/$platform", 0755, true);
            mkdir($tempDir . "/$platform/assets", 0755, true);
            file_put_contents($tempDir . "/$platform/_expo/static/js/$platform/index-abc123.hbc", 'bundle');
            file_put_contents($tempDir . "/$platform/assets/0123abcd", 'png');
            file_put_contents($tempDir . "/$platform/index.bundle", 'ignored: not listed in metadata.json');
            file_put_contents($tempDir . "/$platform/metadata.json", json_encode([
                'version' => 0,
                'bundler' => 'metro',
                'fileMetadata' => [$platform => [
                    'bundle' => "_expo/static/js/$platform/index-abc123.hbc",
                    'assets' => [['path' => 'assets/0123abcd', 'ext' => 'png']],
                ]],
            ]));
        }

        // Create zip file
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $this->addDirToZip($zip, $tempDir, '');
        $zip->close();

        // Clean up temp directory
        $this->removeDirectory($tempDir);

        $response = $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/test-project/upload', [
                'file' => new UploadedFile($zipPath, 'test.zip', 'application/zip', null, true),
                'runtimeVersion' => '1.0.0',
                'commitHash' => 'abc123',
                'commitMessage' => 'Test commit'
            ]);

        $response->assertStatus(200)
            ->assertJson(['message' => 'Update uploaded successfully']);

        // Verify manifest was created
        $this->assertDatabaseHas('expo_manifests', [
            'project_id' => $this->project->id,
            'platform' => 'ios',
            'runtime_version' => '1.0.0',
            'metadata->commitHash' => 'abc123',
            'metadata->commitMessage' => 'Test commit'
        ]);

        $this->assertDatabaseHas('expo_manifests', [
            'project_id' => $this->project->id,
            'platform' => 'android',
            'runtime_version' => '1.0.0',
            'metadata->commitHash' => 'abc123',
            'metadata->commitMessage' => 'Test commit'
        ]);

        // Only the files listed in metadata.json are stored
        $this->assertDatabaseHas('expo_assets', ['key' => 'index-abc123', 'file_extension' => 'hbc']);
        $this->assertDatabaseHas('expo_assets', ['key' => '0123abcd', 'file_extension' => 'png', 'content_type' => 'image/png']);
        $this->assertDatabaseMissing('expo_assets', ['key' => 'index']);
        $this->assertDatabaseCount('expo_assets', 4);

        // Clean up
        unlink($zipPath);
    }

    /**
     * Upload an update for ios and android through the real endpoint; each platform gets its
     * own content for the shared asset key 0123abcd.
     */
    protected function uploadUpdate(string $tag): void
    {
        $tempDir = storage_path('app/temp/extract_' . uniqid());
        $zipPath = storage_path('app/temp/update_' . uniqid() . '.zip');
        mkdir($tempDir, 0755, true);
        file_put_contents($tempDir . '/expoconfig.json', json_encode(['version' => '1.0.0']));
        foreach (['ios', 'android'] as $platform) {
            mkdir($tempDir . "/$platform/_expo/static/js/$platform", 0755, true);
            mkdir($tempDir . "/$platform/assets", 0755, true);
            file_put_contents($tempDir . "/$platform/_expo/static/js/$platform/index-abc123.hbc", "bundle-$platform-$tag");
            file_put_contents($tempDir . "/$platform/assets/0123abcd", "png-$platform-$tag");
            file_put_contents($tempDir . "/$platform/metadata.json", json_encode([
                'version' => 0,
                'bundler' => 'metro',
                'fileMetadata' => [$platform => [
                    'bundle' => "_expo/static/js/$platform/index-abc123.hbc",
                    'assets' => [['path' => 'assets/0123abcd', 'ext' => 'png']],
                ]],
            ]));
        }
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $this->addDirToZip($zip, $tempDir, '');
        $zip->close();
        $this->removeDirectory($tempDir);

        $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/test-project/upload', [
                'file' => new UploadedFile($zipPath, 'test.zip', 'application/zip', null, true),
                'runtimeVersion' => '1.0.0',
                'commitHash' => $tag,
                'commitMessage' => 'Test commit',
            ])
            ->assertStatus(200);
        @unlink($zipPath);
    }

    protected function assetHeaders(string $platform = 'ios', array $extra = []): array
    {
        return array_merge([
            'expo-protocol-version' => '1',
            'expo-platform' => $platform,
            'expo-runtime-version' => '1.0.0',
            'accept' => 'application/json',
        ], $extra);
    }

    /** @test */
    public function an_uploaded_asset_is_served_by_the_project_route()
    {
        $this->uploadUpdate('v1');

        $response = $this->withHeaders($this->assetHeaders())->get('/expo-updates/test-project/asset/0123abcd');
        $response->assertStatus(200);
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('png-ios-v1', $response->streamedContent());

        $bundle = $this->withHeaders($this->assetHeaders())->get('/expo-updates/test-project/asset/index-abc123');
        $bundle->assertStatus(200);
        $this->assertSame('bundle-ios-v1', $bundle->streamedContent());
    }

    /** @test */
    public function an_uploaded_asset_is_served_by_the_default_route_with_the_project_from_the_header_or_the_config()
    {
        $this->uploadUpdate('v1');

        config(['expo-updates.default_project' => null]);
        $byHeader = $this->withHeaders($this->assetHeaders('ios', ['expo-project-id' => $this->project->id]))
            ->get('/expo-updates/asset/0123abcd');
        $byHeader->assertStatus(200);
        $this->assertSame('image/png', $byHeader->headers->get('Content-Type'));
        $this->assertSame('png-ios-v1', $byHeader->streamedContent());

        config(['expo-updates.default_project' => 'test-project']);
        $this->flushHeaders();
        $byConfig = $this->withHeaders($this->assetHeaders('android'))->get('/expo-updates/asset/0123abcd');
        $byConfig->assertStatus(200);
        $this->assertSame('png-android-v1', $byConfig->streamedContent());

        config(['expo-updates.default_project' => null]);
        $this->flushHeaders();
        $this->withHeaders($this->assetHeaders())->get('/expo-updates/asset/0123abcd')->assertStatus(404);
    }

    /** @test */
    public function a_key_shared_by_several_manifests_resolves_to_the_requested_platform_and_latest_update()
    {
        $this->uploadUpdate('v1');
        $this->travel(1)->minutes();
        $this->uploadUpdate('v2');
        $this->assertDatabaseCount('expo_assets', 8);

        $ios = $this->withHeaders($this->assetHeaders('ios'))->get('/expo-updates/test-project/asset/0123abcd');
        $this->assertSame('png-ios-v2', $ios->streamedContent());
        $this->flushHeaders();
        $android = $this->withHeaders($this->assetHeaders('android'))->get('/expo-updates/test-project/asset/0123abcd');
        $this->assertSame('png-android-v2', $android->streamedContent());

        // the latest file is gone from the disk: the previous one is served, not a 500
        $latestIos = \LaravelExpoUpdates\Models\Asset::query()
            ->join('expo_manifests', 'expo_manifests.id', '=', 'expo_assets.manifest_id')
            ->where('expo_manifests.platform', 'ios')->where('expo_assets.key', '0123abcd')
            ->orderByDesc('expo_manifests.created_at')->select('expo_assets.*')->first();
        Storage::disk('public')->delete($latestIos->path);
        $this->flushHeaders();
        $fallback = $this->withHeaders($this->assetHeaders('ios'))->get('/expo-updates/test-project/asset/0123abcd');
        $fallback->assertStatus(200);
        $this->assertSame('png-ios-v1', $fallback->streamedContent());
    }

    /** @test */
    public function it_handles_invalid_zip_file()
    {
        $response = $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/test-project/upload', [
                'file' => UploadedFile::fake()->create('test.zip', 100, 'application/zip'),
                'runtimeVersion' => '1.0.0',
                'commitHash' => 'abc123',
                'commitMessage' => 'Test commit'
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['error']);
    }

    /** @test */
    public function it_handles_missing_expo_config()
    {
        // Create a test zip file without expoconfig.json  
        $tempDir = storage_path('app/temp/extract_' . uniqid());
        mkdir($tempDir, 0755, true);
        
        // Create an empty file just so zip has something
        file_put_contents($tempDir . '/dummy.txt', 'dummy');

        // Create zip file
        $zipPath = storage_path('app/temp/test_' . uniqid() . '.zip');
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            $this->fail('Failed to create test zip file');
        }
        $this->addDirToZip($zip, $tempDir, '');
        $zip->close();

        $response = $this->withToken('test-upload-token-123')
            ->postJson('/expo-updates/test-project/upload', [
                'file' => new UploadedFile($zipPath, 'test.zip', 'application/zip', null, true),
                'runtimeVersion' => '1.0.0',
                'commitHash' => 'abc123',
                'commitMessage' => 'Test commit'
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure(['error']);

        // Clean up
        unlink($zipPath);
        $this->removeDirectory($tempDir);
    }

    protected function addDirToZip(ZipArchive $zip, string $dir, string $basePath): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($files as $file) {
            if ($file->isDir()) {
                continue;
            }

            $filePath = $file->getRealPath();
            $relativePath = $basePath . substr($filePath, strlen($dir) + 1);
            $zip->addFile($filePath, $relativePath);
        }
    }

    protected function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($dir);
    }
} 