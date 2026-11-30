<?php

declare(strict_types=1);

namespace App\Tests\Module\Landing\Service;

use App\Module\Account\Service\RegistrationGate;
use App\Module\Landing\Service\ComparisonPages;
use App\Module\Landing\Service\FeaturePages;
use App\Module\Landing\Service\PublicPages;
use App\Site\SiteHost;
use App\Tests\Support\ComparisonFixtures;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PublicPagesTest extends KernelTestCase
{
    private const array FEATURE_SLUGS = ['board', 'workflow-rules', 'interactive-sessions', 'document-review', 'inbox', 'agent-review', 'live-review', 'analytics'];

    private string $fixtures = '';

    #[\Override]
    protected function tearDown(): void
    {
        if ('' !== $this->fixtures) {
            ComparisonFixtures::remove($this->fixtures);
        }
        parent::tearDown();
    }

    public function test_paths_hold_the_list_and_the_path_of_each_page(): void
    {
        $paths = $this->publicPages('site.example')->paths();

        self::assertContains('/compare', $paths);
        self::assertContains('/compare/'.ComparisonFixtures::SLUG, $paths);
    }

    public function test_has_comparisons_is_false_with_no_site_host(): void
    {
        self::assertFalse($this->publicPages('')->hasComparisons());
    }

    public function test_has_comparisons_is_true_with_a_site_host_and_a_page(): void
    {
        self::assertTrue($this->publicPages('site.example')->hasComparisons());
    }

    public function test_has_comparisons_is_false_with_a_site_host_and_no_page(): void
    {
        $empty = sys_get_temp_dir().'/compare-empty-'.bin2hex(random_bytes(4));
        $siteHost = new SiteHost('site.example', 'http://localhost');

        $pages = $this->publicPages('site.example', new ComparisonPages($empty, $siteHost, 'http://localhost'));

        self::assertFalse($pages->hasComparisons());
    }

    public function test_a_comparison_page_and_the_list_are_public_and_site_routes(): void
    {
        $pages = $this->publicPages('site.example');

        foreach (['app_compare', 'app_compare_list'] as $route) {
            self::assertTrue($pages->isPublic($route));
            self::assertTrue($pages->isSiteRoute($route));
            self::assertTrue($pages->isSiteOnlyRoute($route));
        }
        self::assertFalse($pages->isSiteOnlyRoute('app_home'));
    }

    public function test_the_sitemap_names_the_list_and_each_page_with_a_site_host_only(): void
    {
        $with = $this->publicPages('site.example')->sitemapUrls();
        $without = $this->publicPages('')->sitemapUrls();

        self::assertContains('https://site.example/compare', $with);
        self::assertContains('https://site.example/compare/'.ComparisonFixtures::SLUG, $with);
        self::assertSame([], array_filter($without, static fn (string $url): bool => str_contains($url, '/compare')));
    }

    public function test_paths_hold_the_features_list_and_the_path_of_each_feature(): void
    {
        $paths = $this->publicPages('site.example')->paths();

        self::assertContains('/features', $paths);
        foreach (self::FEATURE_SLUGS as $slug) {
            self::assertContains('/features/'.$slug, $paths);
        }
    }

    public function test_the_features_are_public_and_site_only_routes(): void
    {
        $pages = $this->publicPages('site.example');

        foreach (['app_features', 'app_feature'] as $route) {
            self::assertTrue($pages->isPublic($route));
            self::assertTrue($pages->isSiteRoute($route));
            self::assertTrue($pages->isSiteOnlyRoute($route));
        }
    }

    public function test_the_sitemap_names_the_features_list_and_each_feature_with_a_site_host_only(): void
    {
        $with = $this->publicPages('site.example')->sitemapUrls();
        $without = $this->publicPages('')->sitemapUrls();

        self::assertContains('https://site.example/features', $with);
        foreach (self::FEATURE_SLUGS as $slug) {
            self::assertContains('https://site.example/features/'.$slug, $with);
        }
        self::assertSame([], array_filter($without, static fn (string $url): bool => str_contains($url, '/features')));
    }

    public function test_the_faq_is_a_public_site_only_route_and_is_in_the_sitemap_with_a_site_host_only(): void
    {
        $pages = $this->publicPages('site.example');

        self::assertTrue($pages->isPublic('app_faq'));
        self::assertTrue($pages->isSiteRoute('app_faq'));
        self::assertTrue($pages->isSiteOnlyRoute('app_faq'));
        self::assertContains('https://site.example/faq', $pages->sitemapUrls());
        self::assertNotContains('/faq', array_map(static fn (string $url): string => (string) parse_url($url, \PHP_URL_PATH), $this->publicPages('')->sitemapUrls()));
        self::assertTrue($pages->hasFaq());
        self::assertFalse($this->publicPages('')->hasFaq());
    }

    public function test_the_about_page_is_a_site_route_in_the_sitemap_of_a_split_instance_only(): void
    {
        $pages = $this->publicPages('site.example');

        self::assertTrue($pages->isPublic('app_site_about'));
        self::assertTrue($pages->isSiteRoute('app_site_about'));
        self::assertFalse($pages->isSiteOnlyRoute('app_site_about'));
        self::assertContains('https://site.example/about', $pages->sitemapUrls());
        self::assertTrue($pages->hasAbout());
        self::assertNotContains('/about', array_map(static fn (string $url): string => (string) parse_url($url, \PHP_URL_PATH), $this->publicPages('')->sitemapUrls()));
        self::assertFalse($this->publicPages('')->hasAbout());
        self::assertFalse($this->publicPages('localhost')->hasAbout());
    }

    public function test_the_blog_is_on_with_a_proxy_host_or_the_static_blog(): void
    {
        self::assertFalse($this->publicPages('')->hasBlog());
        $comparisons = static::getContainer()->get(ComparisonPages::class);
        self::assertInstanceOf(ComparisonPages::class, $comparisons);

        self::assertTrue($this->publicPages('', $comparisons, blogProxyHost: 'blog.example.com')->hasBlog());
        self::assertTrue($this->publicPages('site.example', $comparisons, blogStatic: true)->hasBlog());
    }

    public function test_the_static_blog_is_off_with_no_site_host(): void
    {
        $pages = $this->publicPages('', blogStatic: true);

        self::assertFalse($pages->hasBlog());
        self::assertNotContains('http://localhost/blog', $pages->sitemapUrls());
    }

    private function publicPages(string $host, ?ComparisonPages $comparisons = null, string $blogProxyHost = '', bool $blogStatic = false): PublicPages
    {
        self::bootKernel();
        $siteHost = new SiteHost($host, 'http://localhost');
        $container = static::getContainer();
        if (null === $comparisons) {
            $this->fixtures = ComparisonFixtures::install($container, $siteHost, 'http://localhost');
            $comparisons = $container->get(ComparisonPages::class);
            self::assertInstanceOf(ComparisonPages::class, $comparisons);
        }
        $urlGenerator = $container->get(UrlGeneratorInterface::class);
        $gate = $container->get(RegistrationGate::class);
        self::assertInstanceOf(UrlGeneratorInterface::class, $urlGenerator);
        self::assertInstanceOf(RegistrationGate::class, $gate);

        return new PublicPages($urlGenerator, $siteHost, $gate, $comparisons, new FeaturePages(\dirname(__DIR__, 4).'/src/Module/Landing/Resources/features', $siteHost, 'http://localhost'), 'http://localhost', $blogProxyHost, $blogStatic);
    }
}
