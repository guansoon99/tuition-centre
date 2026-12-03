<?php

namespace Tests\Unit;

use App\Models\Material;
use App\Support\CourseMedia;
use App\Support\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

/**
 * Images saved with the server's IP (or the bare domain) in their address
 * timed out once the IP was closed to everything but Cloudflare. Course media
 * links are kept and shown as plain paths, which work on any address.
 */
class CourseMediaRelativeUrlTest extends TestCase
{
    public function test_the_server_ip_and_bare_domain_become_paths(): void
    {
        $html = '<p><img src="https://157.245.149.36/courses/1/media/materials/a.webp">'
            .'<img src="https://osterqin.com/courses/1/media/materials/b.webp" width="300"></p>';

        $out = CourseMedia::relativeUrls($html);

        $this->assertStringContainsString('src="/courses/1/media/materials/a.webp"', $out);
        $this->assertStringContainsString('src="/courses/1/media/materials/b.webp" width="300"', $out);
        $this->assertStringNotContainsString('157.245', $out);
    }

    public function test_other_links_are_left_alone(): void
    {
        $html = '<p><a href="https://example.com/courses/1/notes">x</a><img src="https://cdn.example.com/pic.webp"></p>';

        $this->assertSame($html, CourseMedia::relativeUrls($html));
    }

    public function test_a_link_in_the_text_itself_is_left_alone(): void
    {
        $html = '<p>See https://157.245.149.36/courses/1/media/materials/a.webp</p>';

        $this->assertSame($html, CourseMedia::relativeUrls($html));
    }

    public function test_saving_stores_a_path(): void
    {
        $clean = HtmlSanitizer::clean('<p><img src="http://157.245.149.36/courses/4/media/materials/c.webp"></p>');

        $this->assertStringContainsString('src="/courses/4/media/materials/c.webp"', $clean);
    }

    public function test_an_old_body_reads_back_as_paths(): void
    {
        $material = new Material;
        $material->setRawAttributes(['body' => '<p><img src="https://157.245.149.36/courses/1/media/materials/a.webp"></p>']);

        $this->assertSame('<p><img loading="lazy" decoding="async" src="/courses/1/media/materials/a.webp"></p>', $material->body);
        $this->assertSame(['a.webp'], CourseMedia::filenamesIn($material->body));
    }

    public function test_images_load_when_they_come_into_view(): void
    {
        $this->assertSame(
            '<p><img loading="lazy" decoding="async" src="/a.webp" width="300"><img loading="eager" src="/b.webp"></p>',
            CourseMedia::lazyImages('<p><img src="/a.webp" width="300"><img loading="eager" src="/b.webp"></p>'),
        );
        $this->assertSame('<p>No images</p>', CourseMedia::lazyImages('<p>No images</p>'));
        $this->assertNull(CourseMedia::lazyImages(null));
    }
}
