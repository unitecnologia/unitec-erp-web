<?php

namespace Tests\Unit;

use App\Support\Erp\LivewireStaticAssets;
use PHPUnit\Framework\TestCase;

class LivewireStaticAssetsTest extends TestCase
{
    public function test_source_and_public_directories_keep_livewire_url_layout(): void
    {
        $root = 'C:\\erp-demo';

        $this->assertSame(
            $root.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'livewire'.DIRECTORY_SEPARATOR.'livewire'.DIRECTORY_SEPARATOR.'dist',
            LivewireStaticAssets::sourceDirectory($root),
        );
        $this->assertSame(
            $root.DIRECTORY_SEPARATOR.'public'.DIRECTORY_SEPARATOR.'livewire',
            LivewireStaticAssets::publicDirectory($root),
        );
    }
}
