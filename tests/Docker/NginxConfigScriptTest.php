<?php

declare(strict_types=1);

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** docker/prod/nginx-config.sh decides which server answers the site host, the docs and the blog. */
final class NginxConfigScriptTest extends TestCase
{
    private string $work = '';

    #[\Override]
    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir().'/nginx-config-'.bin2hex(random_bytes(4));
        new Filesystem()->mkdir([$this->work.'/runtime/snippets', $this->work.'/runtime/http.d', $this->work.'/docs', $this->work.'/blog/blog']);
        file_put_contents($this->work.'/resolv.conf', "nameserver 10.0.0.2\n");
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->work);
    }

    public function test_a_split_instance_gets_a_site_server_with_the_docs_and_the_blog(): void
    {
        $this->stampedDocs();

        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_PROXY_HOST' => 'blog.example.com']);

        $site = $this->read('runtime/http.d/site.conf');
        self::assertStringContainsString('server_name loupe.ac;', $site);
        self::assertStringContainsString('listen 8080;', $site);
        self::assertStringNotContainsString('listen 80;', $site);
        self::assertStringContainsString('include /etc/nginx/snippets/common.conf;', $site);
        self::assertStringContainsString('location = /landing/explainer.html', $site);
        self::assertStringContainsString('include /etc/nginx/runtime/snippets/site-*.conf;', $site);
        self::assertMatchesRegularExpression('#location / \{\s*rewrite \^ /index\.php last;\s*\}#', $site);
        self::assertStringNotContainsString('try_files', $site);
        self::assertStringContainsString('alias '.$this->work.'/docs/;', $this->read('runtime/snippets/site-docs.conf'));
        self::assertStringContainsString('proxy_set_header Cookie "";', $this->read('runtime/snippets/site-blog.conf'));
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/app-docs.conf');
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/app-blog.conf');
    }

    public function test_one_host_for_both_roles_gets_the_docs_and_the_blog_on_the_app_server(): void
    {
        $this->stampedDocs();

        $this->generate(['SITE_HOST' => 'app.example', 'DEFAULT_URI' => 'https://app.example:8443/', 'BLOG_PROXY_HOST' => 'blog.example.com']);

        self::assertFileDoesNotExist($this->work.'/runtime/http.d/site.conf');
        self::assertFileExists($this->work.'/runtime/snippets/app-docs.conf');
        self::assertFileExists($this->work.'/runtime/snippets/app-blog.conf');
    }

    public function test_an_instance_with_no_site_host_serves_no_docs(): void
    {
        $this->stampedDocs();

        $this->generate(['SITE_HOST' => '', 'DEFAULT_URI' => 'https://app.example', 'BLOG_PROXY_HOST' => 'blog.example.com']);

        self::assertFileDoesNotExist($this->work.'/runtime/http.d/site.conf');
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/app-docs.conf');
        self::assertFileExists($this->work.'/runtime/snippets/app-blog.conf');
    }

    public function test_the_docs_location_needs_stamped_docs(): void
    {
        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_PROXY_HOST' => '']);

        self::assertFileExists($this->work.'/runtime/http.d/site.conf');
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/site-docs.conf');
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/site-blog.conf');
    }

    public function test_a_later_run_drops_what_an_earlier_one_wrote(): void
    {
        $this->stampedDocs();
        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_PROXY_HOST' => 'blog.example.com']);

        $this->generate(['SITE_HOST' => '', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_PROXY_HOST' => '']);

        self::assertSame([], glob($this->work.'/runtime/snippets/*') ?: []);
        self::assertFileDoesNotExist($this->work.'/runtime/http.d/site.conf');
    }

    public function test_the_static_blog_serves_each_post_with_no_trailing_slash(): void
    {
        $this->stampedBlog();

        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_STATIC' => '1']);

        $blog = $this->read('runtime/snippets/site-blog.conf');
        self::assertStringContainsString('root '.$this->work.'/blog;', $blog);
        self::assertStringContainsString('location = /blog {', $blog);
        self::assertStringContainsString('location = /blog/ {', $blog);
        self::assertStringContainsString('rewrite ^(/blog/.+?)(?:/|\.html)$ $1 permanent;', $blog);
        self::assertStringContainsString('try_files $uri $uri.html =404;', $blog);
        self::assertStringNotContainsString('proxy_pass', $blog);
    }

    public function test_the_proxy_host_wins_over_the_static_blog(): void
    {
        $this->stampedBlog();

        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_STATIC' => '1', 'BLOG_PROXY_HOST' => 'blog.example.com']);

        self::assertStringContainsString('proxy_pass', $this->read('runtime/snippets/site-blog.conf'));
    }

    public function test_the_static_blog_needs_the_switch_a_site_host_and_a_stamped_blog(): void
    {
        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_STATIC' => '1']);
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/site-blog.conf');

        $this->stampedBlog();
        $this->generate(['SITE_HOST' => 'loupe.ac', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_STATIC' => '']);
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/site-blog.conf');

        $this->generate(['SITE_HOST' => '', 'DEFAULT_URI' => 'https://app.loupe.ac', 'BLOG_STATIC' => '1']);
        self::assertFileDoesNotExist($this->work.'/runtime/snippets/app-blog.conf');
    }

    public function test_it_refuses_a_site_host_that_is_not_a_bare_host_name(): void
    {
        $process = $this->process(['SITE_HOST' => 'loupe.ac; include /etc/passwd', 'DEFAULT_URI' => 'https://app.loupe.ac']);
        $process->run();

        self::assertNotSame(0, $process->getExitCode());
        self::assertFileDoesNotExist($this->work.'/runtime/http.d/site.conf');
    }

    private function stampedDocs(): void
    {
        file_put_contents($this->work.'/docs/index.html', '<html></html>');
    }

    private function stampedBlog(): void
    {
        file_put_contents($this->work.'/blog/blog/index.html', '<html></html>');
    }

    /** @param array<string, string> $env */
    private function generate(array $env): void
    {
        $process = $this->process($env);
        $process->mustRun();
    }

    /** @param array<string, string> $env */
    private function process(array $env): Process
    {
        return new Process(['bash', \dirname(__DIR__, 2).'/docker/prod/nginx-config.sh'], null, [
            'NGINX_SNIPPET_DIR' => $this->work.'/runtime/snippets',
            'NGINX_HTTP_DIR' => $this->work.'/runtime/http.d',
            'DOCS_ROOT' => $this->work.'/docs',
            'RESOLV_CONF' => $this->work.'/resolv.conf',
            'BLOG_ROOT' => $this->work.'/blog',
            'BLOG_PROXY_HOST' => '',
            'BLOG_STATIC' => '',
            ...$env,
        ]);
    }

    private function read(string $path): string
    {
        self::assertFileExists($this->work.'/'.$path);

        return (string) file_get_contents($this->work.'/'.$path);
    }
}
