<?php

declare(strict_types=1);

namespace Fomvasss\MediaLibraryExtension\Tests;

class PrivateArticle extends Article
{
    protected $table = 'articles';

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('files')->useDisk('private');
    }
}
