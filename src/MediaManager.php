<?php

namespace Fomvasss\MediaLibraryExtension;

use Fomvasss\MediaLibraryExtension\Actions\UploadMediaTemporaryFile;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

class MediaManager
{
    protected $userId = null;

    /**
     * Who performs mediaManageRefresh(): the owner check of temporary uploads in strict mode
     */
    protected $actorId = null;

    /**
     * Manage (upload, update, delete) files & save Media with Request object.
     *
     * @param Model $model
     * @param Request $request
     * @throws \Exception
     */
    public function manage(Model $model, Request $request)
    {
        $this->userId = null;

        if (($user = $request->user()) && config('media-library-extension.use_auth_user')) {
            $this->userId = $user->id;
        }

        // Multiple
        foreach ($model->getMediaMultipleCollections() as $collectionName) {
            $this->processMultiple($model, $request, $collectionName);
        }

        // Single
        foreach ($model->getMediaSingleCollections() as $collectionName) {
            $this->processSingle($model, $request, $collectionName);
        }

        // Process deleted
        $this->processDeleted($model, $request);
    }

    /**
     * Sync, update, delete files & save Media with PHP array.
     *
     * @param Model $model
     * @param array $data
     * @param null $user
     */
    public function manageRefresh(Model $model, array $data, $user = null)
    {
        $this->userId = null;
        $this->actorId = $user?->getKey() ?? auth()->id();

        if ($user && config('media-library-extension.use_auth_user')) {
            $this->userId = $user->id;
        } elseif (($user = auth()->user()) && config('media-library-extension.use_auth_user')) {
            $this->userId = $user->id;
        }

        // Multiple
        foreach ($model->getMediaMultipleCollections() as $collectionName) {
            if (isset($data[$collectionName])) {
                foreach ($data[$collectionName] as $item) {
                    if (is_array($item)) {
                        $this->manageRefreshItem($model, $item, $collectionName);
                    }
                }
            }
        }

        // Single
        foreach ($model->getMediaSingleCollections() as $collectionName) {
            if (isset($data[$collectionName])) {
                $this->manageRefreshItem($model, $data[$collectionName], $collectionName);
            }
        }

        // Process deleted
        if ($arr = Arr::get($data, config('media-library-extension.deleted_request_input'))) {
            $needDeleted = is_array($arr) ? $arr : [$arr];
            foreach ($needDeleted as $id) {
                $this->strictRefresh()
                    ? $this->findModelMedia($model, $id)?->delete()
                    : Media::find($id)?->delete();
            }
        }
    }

    /**
     *
     * @param Model $model
     * @param array $attrs
     *  id string ID Media
     *  is_active=true boolean sometimes
     *  is_main=false boolean sometimes
     *  weight int sometimes
     *  title string sometimes
     *  alt int sometimes
     *  delete boolean sometimes If true - delete the file
     * @param string $collectionName
     * @return |null
     */
    public function manageRefreshItem(Model $model, array $attrs, string $collectionName)
    {
        $media = null;
        $strict = $this->strictRefresh();

        // In strict mode the owner is never taken from the input data
        if ($strict) {
            unset($attrs['user_id']);
        }

        // Delete media
        if (isset($attrs['delete']) && $this->comparisonBooleanValue($attrs['delete'])) {
            if (!empty($attrs['id'])) {
                $media = $strict ? $this->findModelMedia($model, $attrs['id']) : Media::find($attrs['id']);
                $media?->delete();
            }

            return $media;

        // Upd params, Model & Regenerate conversions
        } elseif (isset($attrs['id']) && ($media = $this->findMedia($attrs['id']))) {
            // In strict mode only own media of the model or an own temporary upload can be attached
            if ($strict && !$this->isModelMedia($media, $model) && !($this->isTemporaryMedia($media) && $this->isTemporaryOwner($media))) {
                return null;
            }

            // Sync new Media with Model
            if ($media->model_type !== $model->getMorphClass()) {

                // If model collection must by single
                if (in_array($collectionName, $model->getMediaSingleCollections())) {
                    $model->getMedia($collectionName)->each(function ($e) {
                        $e->delete();
                    });
                }

                $media->setAttribute('model_id', $model->getKey());
                $media->setAttribute('model_type', $model->getMorphClass());
                $media->setAttribute('collection_name', $collectionName);
                $media->forgetCustomProperty(UploadMediaTemporaryFile::SESSION_PROPERTY);
                $media->save();

                if ($collection = $model->getMediaCollection($collectionName)) {
                    if ($collection->diskName !== '') {
                        $this->moveToDisk($media, $collection->diskName, $collection->conversionsDiskName ?: $collection->diskName);
                    }
                }

                Artisan::call('media-library:regenerate', ['--ids' => $media->id, '--force' => true,]);
            }
            
            $this->setExpandParams($media, $attrs, $collectionName);
        }

        return $media;
    }

    /**
     * Moves the media files (original, conversions, responsive images) to other disks keeping the media id:
     * copies the files, switches `disk` / `conversions_disk`, then deletes the old copies.
     * Spatie's Media::move() changes the id, so references to the media (API, logs) would break.
     */
    public function moveToDisk(Media $media, string $diskName, ?string $conversionsDiskName = null): Media
    {
        $conversionsDiskName ??= $diskName;

        if ($media->disk === $diskName && $media->conversions_disk === $conversionsDiskName) {
            return $media;
        }

        $pathGenerator = PathGeneratorFactory::create($media);
        $directories = array_unique([
            "{$media->disk}|{$diskName}|" . rtrim($pathGenerator->getPath($media), '/'),
            "{$media->conversions_disk}|{$conversionsDiskName}|" . rtrim($pathGenerator->getPathForConversions($media), '/'),
            "{$media->conversions_disk}|{$conversionsDiskName}|" . rtrim($pathGenerator->getPathForResponsiveImages($media), '/'),
        ]);

        $copied = [];
        foreach ($directories as $directory) {
            [$from, $to, $path] = explode('|', $directory, 3);
            if ($from === $to) {
                continue;
            }
            foreach (Storage::disk($from)->allFiles($path) as $file) {
                if (isset($copied["{$from}|{$file}"])) {
                    continue;
                }
                Storage::disk($to)->writeStream($file, Storage::disk($from)->readStream($file));
                $copied["{$from}|{$file}"] = true;
            }
        }

        $media->forceFill(['disk' => $diskName, 'conversions_disk' => $conversionsDiskName])->save();

        foreach ($directories as $directory) {
            [$from, $to, $path] = explode('|', $directory, 3);
            if ($from !== $to) {
                Storage::disk($from)->deleteDirectory($path);
            }
        }

        return $media;
    }

    /**
     * @param Model $entity
     * @param UploadedFile $uploadedFile
     * @param string $collectionName
     * @return Media
     */
    public function saveSimple(Model $entity, UploadedFile $uploadedFile, string $collectionName): Media
    {
        $originalName = $uploadedFile->getClientOriginalName();

        $filenameGenerator = config('media-library-extension.filename_generator');
        $filename = $filenameGenerator::get($originalName);

        $media = $entity->addMedia($uploadedFile)
            ->usingFileName($filename)
            ->toMediaCollection($collectionName);

        if ($userId = $this->resolveUserId()) {
            $media->setAttribute('user_id', $userId);
            $media->save();
        }
        return $media;
    }

    /**
     * @param Model $entity
     * @param string $base64
     * @param string $collectionName
     * @return Media
     */
    public function saveSimpleBase64(Model $entity, string $base64, string $collectionName): Media
    {
        if ($filenameGenerator = config('media-library-extension.filename_generator_base64')) {
            $filename = $filenameGenerator::get();
        } else {
            $filename = Str::random() . '.jpg';
        }

        $media = $entity->addMediaFromBase64($base64)
            ->usingFileName($filename)
            ->toMediaCollection($collectionName);

        if ($userId = $this->resolveUserId()) {
            $media->setAttribute('user_id', $userId);
            $media->save();
        }

        return $media;
    }

    /**
     * Save expand item.
     *
     * @param Model $model
     * @param array $attrs
     *  id int
     *  url string URL to download media
     *  file file File for upload
     *  base64 string Base64 string
     *  is_active=true boolean
     *  is_main=false boolean
     *  weight int
     *  title string
     *  alt string
     *  delete boolean
     *  user_id string
     * @param string $collectionName
     * @return null|\Spatie\MediaLibrary\Models\Media
     */
    public function saveExpand(Model $model, array $attrs, string $collectionName)
    {
        $media = null;

        // Delete Media
        if (isset($attrs['delete']) && $this->comparisonBooleanValue($attrs['delete'])) {
            if (!empty($attrs['id']) && ($media = $model->media->firstWhere('id', $attrs['id']))) {
                $media->delete();
            }

            return $media;

        // Upload file by URL
        } elseif (empty($attrs['id']) && isset($attrs['url'])) {
            $filenameGenerator = config('media-library-extension.filename_generator');
            $filename = $filenameGenerator::get($attrs['url']);

            $media = $model->addMediaFromUrl($attrs['url'])
                ->usingFileName($filename)
                ->toMediaCollection($collectionName);

        // Save from local path
        } elseif (empty($attrs['id']) && isset($attrs['path'])) {
            $filenameGenerator = config('media-library-extension.filename_generator');
            $filename = $filenameGenerator::get($attrs['path']);

            $media = $model->addMedia($attrs['path'])
                ->usingFileName($filename)
                ->toMediaCollection($collectionName);

            if (!empty($attrs['remove_origin_path']) && is_file($attrs['remove_origin_path'])) {
                unlink($attrs['remove_origin_path']);
            }

        // Upload from base64
        } elseif (empty($attrs['id'])
            && isset($attrs['base64'])
            && is_string($attrs['base64'])
            && strpos($attrs['base64'], ';base64') !== false) {

            $media = $this->saveSimpleBase64($model, $attrs['base64'], $collectionName);

        // Upload new Media
        } elseif (empty($attrs['id']) && isset($attrs['file']) && $attrs['file'] instanceof UploadedFile) {

            $uploadedFile = $attrs['file'];
            $originalName = $uploadedFile->getClientOriginalName();

            $filenameGenerator = config('media-library-extension.filename_generator');
            $filename = $filenameGenerator::get($originalName);

            $media = $model->addMedia($attrs['file'])
                ->usingFileName($filename)
                ->toMediaCollection($collectionName);

        // Update columns for existing Media
        } elseif (!empty($attrs['id'])) {
            $media = $model->media->firstWhere('id', $attrs['id']);
        }

        // Save additions params
        if ($media) {
            $this->setExpandParams($media, $attrs, $collectionName);
        }

        return $media;
    }

    /**
     * @param $media
     * @param array $attrs
     * @param $collectionName
     */
    protected function setExpandParams($media, array $attrs, $collectionName)
    {
        $isActive = isset($attrs['is_active'])
            ? $this->comparisonBooleanValue($attrs['is_active'])
            : true;
        $isMain = isset($attrs['is_main'])
            ? $this->comparisonBooleanValue($attrs['is_main'])
            : false;
        $userId = $this->resolveUserId($attrs['user_id'] ?? null);

        if ($isMain && ($model = $media->model)) {
            // Unset is_main other media collecion for this model
            $model->media()
                ->where('collection_name', $collectionName)
                ->update(['is_main' => false]);
        }

        $media->setAttribute('is_active', $isActive);
        $media->setAttribute('is_main', $isMain);

        // Set custom properties
        foreach (config('media-library-extension.expand.allowed_custom_properties', []) as $property) {
            if (isset($attrs[$property])) {
                $media->setCustomProperty($property, $attrs[$property]);
            }
        }

        // Set media weight
        if (isset($attrs['weight'])) {
            $media->setAttribute('order_column', (int)$attrs['weight']);
        }
        // User (owner) media
        if ($userId) {
            $media->setAttribute('user_id', $userId);
        }

        $media->save();
    }

    /**
     * @param Model $model
     * @param Request $request
     * @param $collectionName
     */
    protected function processMultiple(Model $model, Request $request, $collectionName)
    {
        $value = $this->requestValue($request, $collectionName);

        if ($request->hasFile($collectionName)) {
            foreach ($request->file($collectionName) as $file) {
                $this->saveSimple($model, $file, $collectionName);
            }
        } elseif (is_array($value)) {
            foreach ($value as $attrs) {
                $this->saveExpand($model, $attrs, $collectionName);
            }
        }

        $weightSuffix = config('media-library-extension.field_suffixes.weight', '_weight');
        if (($weight = $request->get($collectionName . $weightSuffix)) && is_array($weight)) {
            foreach ($weight as $mediaId => $value) {
                $model->media()
                    ->where('collection_name', $collectionName)
                    ->where('id', $mediaId)->update(['order_column' => $value]);
            }
        }

        $this->setCustomProperty($model, $request, $collectionName);

        $deletedSuffix = config('media-library-extension.field_suffixes.deleted', '_deleted');
        if (($ids = $request->get($collectionName . $deletedSuffix)) && is_array($ids)) {
            foreach ($ids as $mediaId) {
                if ($mediaId && ($media = $model->media->firstWhere('id', $mediaId))) {
                    $media->delete();
                }
            }
        }
    }

    /**
     * @param Model $entity
     * @param Request $request
     * @param $collectionName
     */
    protected function processSingle(Model $model, Request $request, $collectionName)
    {
        $media = null;
        $value = $this->requestValue($request, $collectionName);

        if (is_array($value)) {
            if (isset($value['file']) && $value['file'] instanceof UploadedFile) {
                $model->getMedia($collectionName)->each(function ($e) {
                    $e->delete();
                });
            }

            if ($value) {
                $this->saveExpand($model, $value, $collectionName);
            }
        } elseif ($value) {

            if ($value instanceof UploadedFile) {
                $model->getMedia($collectionName)->each(function ($e) {
                    $e->delete();
                });
                $media = $this->saveSimple($model, $request->file($collectionName), $collectionName);
            } elseif (strpos($value, ';base64') !== false) {
                $model->getMedia($collectionName)->each(function ($e) {
                    $e->delete();
                });
                $media = $this->saveSimpleBase64($model, $value, $collectionName);
            }
        }

        $this->setCustomProperty($model, $request, $collectionName, $media);

        $deletedSuffix = config('media-library-extension.field_suffixes.deleted', '_deleted');
        if ($mediaId = $request->get($collectionName . $deletedSuffix)) {
            if ($media = $model->media->firstWhere('id', $mediaId)) {
                $media->delete();
            }
        }
    }

    /**
     * Collection data from request fields and files. Not $request->{$collectionName}: a collection
     * named like a Symfony Request property (files, query, request, headers...) returns that property instead
     */
    protected function requestValue(Request $request, string $collectionName)
    {
        return $request->all()[$collectionName] ?? null;
    }

    public function setCustomProperty(Model $model, Request $request, string $collectionName, ?Media $mediaNew = null)
    {
        $customSuffix = config('media-library-extension.field_suffixes.custom', '_custom');
        $props = Arr::wrap($request->get($collectionName . $customSuffix));

        foreach ($props as $mediaId => $prop) {
            if (\is_array($prop) && ($media = $mediaNew ?: $model->media->firstWhere('id', $mediaId))) {
                foreach ($prop as $key => $val) {
                    $media->setCustomProperty($key, $val);
                }
                $media->save();
            }
        }
    }

    /**
     * @param Model $model
     * @param Request $request
     */
    public function processDeleted(Model $model, Request $request)
    {
        $deletedRequestInput = config('media-library-extension.deleted_request_input');

        if ($request->{$deletedRequestInput}) {

            $deletedIds = is_array($request->{$deletedRequestInput})
                ? $request->{$deletedRequestInput}
                : [$request->{$deletedRequestInput}];

            $issetIds = $model->media->pluck('id')->toArray();
            $deletedIds = array_intersect($deletedIds, $issetIds);

            foreach ($deletedIds as $mediaId) {
                if ($media = $model->media->firstWhere('id', $mediaId)) {
                    $media->delete();
                }
            }
        }
    }

    protected function resolveUserId(mixed $explicit = null): mixed
    {
        if ($explicit) {
            return $explicit;
        }
        if ($this->userId) {
            return $this->userId;
        }
        if (config('media-library-extension.use_auth_user')) {
            return auth()->id();
        }
        return null;
    }

    /**
     * @param $value
     * @return bool
     */
    protected function comparisonBooleanValue($value): bool
    {
        return ($value === "true" || $value === "1" || $value === true || $value === 1);
    }

    /**
     * @return string
     */
    protected function mediaClass(): string
    {
        return config('media-library.media_model');
    }

    protected function strictRefresh(): bool
    {
        return (bool) config('media-library-extension.strict_refresh', false);
    }

    protected function findMedia(mixed $id): ?Media
    {
        if (!$this->isValidMediaId($id)) {
            return null;
        }

        return $this->mediaClass()::find($id);
    }

    protected function findModelMedia(Model $model, mixed $id): ?Media
    {
        if (!$this->isValidMediaId($id)) {
            return null;
        }

        return $model->media()->whereKey($id)->first();
    }

    protected function isModelMedia(Media $media, Model $model): bool
    {
        return $media->model_type === $model->getMorphClass()
            && (string) $media->model_id === (string) $model->getKey();
    }

    protected function isTemporaryMedia(Media $media): bool
    {
        $temporaryClass = config('media-library-extension.temporary.model');

        return $media->model_type === (new $temporaryClass)->getMorphClass();
    }

    /**
     * Upload by a user — only the same user; anonymous upload from a session — only the same session;
     * without both (stateless API) the id itself is the only secret, as before
     */
    protected function isTemporaryOwner(Media $media): bool
    {
        if (!empty($media->user_id)) {
            return (string) $media->user_id === (string) $this->actorId;
        }

        if ($hash = $media->getCustomProperty(UploadMediaTemporaryFile::SESSION_PROPERTY)) {
            return request()->hasSession()
                && hash_equals($hash, UploadMediaTemporaryFile::sessionHash(request()->session()->getId()));
        }

        return true;
    }

    /**
     * Arbitrary input must not reach the query as a key: on PostgreSQL a non-uuid string
     * for a uuid column throws instead of returning nothing
     */
    protected function isValidMediaId(mixed $id): bool
    {
        if (!is_string($id) && !is_int($id)) {
            return false;
        }

        $mediaClass = $this->mediaClass();

        if (in_array(\Illuminate\Database\Eloquent\Concerns\HasUuids::class, class_uses_recursive($mediaClass))) {
            return Str::isUuid((string) $id);
        }

        return true;
    }
}
