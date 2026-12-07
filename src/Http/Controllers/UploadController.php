<?php

namespace LaravelExpoUpdates\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LaravelExpoUpdates\Services\ManifestService;
use LaravelExpoUpdates\Services\AssetService;
use LaravelExpoUpdates\Models\Project;
use LaravelExpoUpdates\Models\Manifest;
use LaravelExpoUpdates\Exceptions\InvalidUpdateException;
use ZipArchive;

/**
 * Controller for handling OTA updates uploads.
 *
 * Expected zip layout (an `expo export` per platform):
 *
 *   expoconfig.json
 *   ios/metadata.json            fileMetadata.ios: { bundle, assets: [{ path, ext }] }
 *   ios/_expo/static/js/ios/index-<hash>.hbc
 *   ios/assets/<hash>
 *   android/...                  optional, same layout
 *
 * The update is built from metadata.json only: its bundle becomes the launch
 * asset and its assets the manifest assets. Any other file in the zip (web
 * bundles, named copies of images, index.bundle...) is ignored.
 */
class UploadController extends Controller
{
    protected const PLATFORMS = ['ios', 'android'];

    protected $manifestService;
    protected $assetService;

    /**
     * Create a new controller instance.
     *
     * @param ManifestService $manifestService
     * @param AssetService $assetService
     */
    public function __construct(ManifestService $manifestService, AssetService $assetService)
    {
        $this->manifestService = $manifestService;
        $this->assetService = $assetService;
    }

    /**
     * Handle the upload of an OTA update.
     *
     * @param Request $request
     * @return Response
     */
    public function upload(Request $request, ?string $projectSlug = null)
    {
        $resolvedProjectSlug = $projectSlug ?: $request->input('projectSlug');

        $request->validate([
            'file' => 'required|file|mimes:zip|max:512000',
            'runtimeVersion' => 'required|string|max:255',
            'commitHash' => 'required|string|max:128',
            'commitMessage' => 'required|string|max:1000',
        ]);

        if (!$resolvedProjectSlug) {
            return response()->json(['error' => 'projectSlug is required'], 422);
        }

        $project = Project::where('slug', $resolvedProjectSlug)->first();
        if (!$project) {
            return response()->json(['error' => 'Project not found'], 404);
        }

        $zipFile = $request->file('file');
        $tempPath = storage_path('app/temp/' . uniqid());
        mkdir($tempPath, 0755, true);

        $storedDirectories = [];

        try {
            // Extract the zip file
            $zip = new ZipArchive;
            if ($zip->open($zipFile->getPathname()) !== true) {
                return response()->json(['error' => 'The uploaded file is not a valid zip archive'], 422);
            }
            $zip->extractTo($tempPath);
            $zip->close();

            // Read the expo config
            $expoConfigPath = $tempPath . '/expoconfig.json';
            $expoConfig = is_file($expoConfigPath) ? json_decode(file_get_contents($expoConfigPath), true) : null;
            if (!is_array($expoConfig)) {
                return response()->json(['error' => 'expoconfig.json is missing or is not valid JSON'], 422);
            }

            // Check every platform before creating anything, so that an
            // incomplete update is never published
            $updates = [];
            foreach (self::PLATFORMS as $platform) {
                $platformPath = $tempPath . '/' . $platform;
                if (!is_dir($platformPath)) {
                    continue;
                }
                $updates[$platform] = $this->readPlatformMetadata($platform, $platformPath);
            }

            if (!$updates) {
                return response()->json(['error' => 'The zip contains no platform folder (ios/ or android/)'], 422);
            }

            DB::transaction(function () use ($updates, $project, $request, $expoConfig, &$storedDirectories) {
                foreach ($updates as $platform => $update) {
                    $manifest = $this->manifestService->createManifest(
                        $project,
                        $platform,
                        $request->runtimeVersion,
                        [
                            'commitHash' => $request->commitHash,
                            'commitMessage' => $request->commitMessage,
                        ],
                        $expoConfig
                    );
                    $storedDirectories[] = 'updates/' . $manifest->id;

                    $this->storeUpdateFiles($manifest, $update);
                }
            });

            return response()->json(['message' => 'Update uploaded successfully']);
        } catch (InvalidUpdateException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            // the database is rolled back: remove the files already stored
            foreach ($storedDirectories as $directory) {
                Storage::disk(config('expo-updates.assets.disk'))->deleteDirectory($directory);
            }

            return response()->json(['error' => $e->getMessage()], 500);
        } finally {
            // Clean up
            if (is_dir($tempPath)) {
                $this->removeDirectory($tempPath);
            }
        }
    }

    /**
     * Read and check {platform}/metadata.json: every file it references must exist.
     *
     * @return array{platformPath: string, bundle: string, assets: array<int, array{path: string, ext: string}>}
     * @throws InvalidUpdateException
     */
    protected function readPlatformMetadata(string $platform, string $platformPath): array
    {
        $metadataPath = $platformPath . '/metadata.json';
        if (!is_file($metadataPath)) {
            throw new InvalidUpdateException("$platform/metadata.json is missing: it lists the bundle and assets of the update");
        }

        $metadata = json_decode(file_get_contents($metadataPath), true);
        $fileMetadata = is_array($metadata) ? ($metadata['fileMetadata'][$platform] ?? null) : null;
        if (!is_array($fileMetadata) || empty($fileMetadata['bundle']) || !is_string($fileMetadata['bundle'])) {
            throw new InvalidUpdateException("$platform/metadata.json has no fileMetadata.$platform.bundle");
        }

        $bundle = $this->checkedRelativePath($platform, $platformPath, $fileMetadata['bundle']);

        $assets = [];
        foreach ($fileMetadata['assets'] ?? [] as $index => $asset) {
            if (!is_array($asset) || empty($asset['path']) || !is_string($asset['path'])) {
                throw new InvalidUpdateException("$platform/metadata.json: fileMetadata.$platform.assets[$index] has no path");
            }
            $assets[] = [
                'path' => $this->checkedRelativePath($platform, $platformPath, $asset['path']),
                'ext' => ltrim((string) ($asset['ext'] ?? ''), '.'),
            ];
        }

        return ['platformPath' => $platformPath, 'bundle' => $bundle, 'assets' => $assets];
    }

    /**
     * @throws InvalidUpdateException
     */
    protected function checkedRelativePath(string $platform, string $platformPath, string $path): string
    {
        $path = ltrim($path, '/');
        if (str_contains($path, '..') || $path === '') {
            throw new InvalidUpdateException("$platform/metadata.json references an invalid path: $path");
        }
        if (!is_file($platformPath . '/' . $path)) {
            throw new InvalidUpdateException("$platform/$path is referenced in $platform/metadata.json but is missing from the zip");
        }

        return $path;
    }

    /**
     * Store the launch bundle and the assets listed in metadata.json.
     */
    protected function storeUpdateFiles(Manifest $manifest, array $update): void
    {
        $bundlePath = $update['bundle'];
        $bundleExtension = pathinfo($bundlePath, PATHINFO_EXTENSION) ?: 'js';

        $launchAsset = $this->assetService->storeAsset(
            $manifest,
            $bundlePath,
            file_get_contents($update['platformPath'] . '/' . $bundlePath),
            'application/javascript',
            $bundleExtension
        );
        $manifest->launch_asset_id = $launchAsset->id;
        $manifest->save();

        foreach ($update['assets'] as $asset) {
            $fullPath = $update['platformPath'] . '/' . $asset['path'];
            $extension = $asset['ext'] ?: pathinfo($asset['path'], PATHINFO_EXTENSION);

            $this->assetService->storeAsset(
                $manifest,
                $asset['path'],
                file_get_contents($fullPath),
                $this->contentTypeFor($extension, $fullPath),
                $extension ?: null
            );
        }
    }

    protected function contentTypeFor(string $extension, string $fullPath): string
    {
        $types = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            'svg' => 'image/svg+xml',
            'ttf' => 'font/ttf',
            'otf' => 'font/otf',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'json' => 'application/json',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'aac' => 'audio/aac',
            'wav' => 'audio/wav',
            'mp4' => 'video/mp4',
            'html' => 'text/html',
            'css' => 'text/css',
            'js' => 'application/javascript',
            'hbc' => 'application/octet-stream',
        ];

        return $types[strtolower($extension)]
            ?? (mime_content_type($fullPath) ?: 'application/octet-stream');
    }

    /**
     * Recursively remove a directory.
     *
     * @param string $dir
     * @return void
     */
    protected function removeDirectory(string $dir)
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

