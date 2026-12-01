<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * Twig environment for the admin templates.
 *
 * Autoescaping is enabled and undefined variables are errors, so user
 * controlled values (object keys, bucket names, user agents) cannot be
 * rendered unescaped by accident.
 */
final readonly class View
{
    private Environment $twig;

    public function __construct(string $viewsDir, string $cacheDir, bool $debug)
    {
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0700, true) && !is_dir($cacheDir)) {
            throw new \RuntimeException("Cannot create the Twig cache directory: {$cacheDir}");
        }

        $this->twig = new Environment(new FilesystemLoader($viewsDir), [
            'autoescape' => 'html',
            'strict_variables' => true,
            'cache' => $cacheDir,
            'auto_reload' => $debug,
        ]);

        $this->twig->addFilter(new TwigFilter('bytes', Bytes::format(...)));
        $this->twig->addFilter(new TwigFilter(
            'datetime',
            static fn(int|string|null $timestamp): string => $timestamp === null || $timestamp === ''
                ? '—'
                : gmdate('Y-m-d H:i:s', (int)$timestamp) . ' UTC'
        ));
    }

    /**
     * @param array<string,mixed> $data
     */
    public function render(string $template, array $data = []): string
    {
        return $this->twig->render($template, $data);
    }
}
