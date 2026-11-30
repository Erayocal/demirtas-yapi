<?php

namespace App\Core;

/**
 * Sade PHP şablonları (templates/). Şablon içinde her çıktı e() ile HTML-kaçışlanır (XSS koruması).
 * Şablon $title ve $layout değişkenlerini ayarlayabilir; sayfa içeriği yerleşime $content olarak geçer.
 */
final class View
{
    public static string $dir = '';

    public static function render(string $template, array $data = [], ?string $layout = 'layouts/app'): string
    {
        $content = self::partial($template, $data, $vars);
        if (array_key_exists('layout', $vars ?? [])) $layout = $vars['layout'];   // şablon kendi yerleşimini seçebilir (null = yerleşimsiz)
        if ($layout === null) return $content;
        return self::partial($layout, array_merge($data, $vars, ['content' => $content]));
    }

    /** Yerleşimsiz şablon. $vars: şablonun tanımladığı değişkenler (title vb.) */
    public static function partial(string $template, array $data = [], ?array &$vars = null): string
    {
        $file = self::$dir . '/' . $template . '.php';
        if (!is_file($file)) throw new \RuntimeException("Şablon yok: $template");
        $render = static function (string $__file, array $__data, ?array &$__vars) {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
            } catch (\Throwable $e) {
                ob_end_clean();
                throw $e;
            }
            $__vars = array_intersect_key(get_defined_vars(), array_flip(['title', 'layout', 'actions', 'description', 'robots', 'head']));
            return ob_get_clean();
        };
        return $render($file, $data, $vars);
    }

    public static function page(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html(self::render($template, $data), $status);
    }
}
