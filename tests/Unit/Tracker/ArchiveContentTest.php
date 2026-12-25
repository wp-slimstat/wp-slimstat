<?php
/** @license GPL-2.0-or-later */
namespace WpSlimstat\Tests\Unit\Tracker;
use Brain\Monkey\Functions;
use SlimStat\Tracker\Utils;
use WpSlimstat\Tests\Unit\WpSlimstatTestCase;

class ArchiveContentTest extends WpSlimstatTestCase
{
    public function test_archive_tracks_the_queried_term_instead_of_the_last_posts_term(): void
    {
        foreach (['is_404', 'is_single', 'is_page', 'is_attachment', 'is_singular', 'is_post_type_archive', 'is_tag', 'is_tax', 'is_category', 'is_paged'] as $name) { Functions\when($name)->justReturn(false); }
        Functions\when('is_tax')->justReturn(true);
        Functions\when('get_queried_object')->justReturn((object) ['term_id' => 42, 'taxonomy' => 'product_cat']);
        $info = Utils::getContentInfo();
        self::assertSame('taxonomy:product_cat', $info['content_type']);
        self::assertSame('42', $info['category']);
    }
}
