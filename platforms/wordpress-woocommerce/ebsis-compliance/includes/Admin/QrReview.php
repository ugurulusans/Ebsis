<?php
namespace Ebsis\Woo\Admin;

use Ebsis\Core\Services\LegacyQrScanner;

final class QrReview
{
    private const LIMIT = 2097152;

    public function run(): string
    {
        $scanner = new LegacyQrScanner();
        $messages = [];
        $scan = static function (string $html,string $label) use ($scanner,&$messages) {
            foreach ($scanner->scanHtml($html,$label) as $hit) {
                $messages[] = sprintf('%s (%d) – %s',$label,$hit->lineNumber,$hit->recommendation);
            }
        };
        foreach (['header.php','footer.php'] as $name) {
            $file = realpath(get_theme_file_path($name));
            $allowed = false;
            foreach ([get_stylesheet_directory(),get_template_directory()] as $root) {
                $dir = realpath($root);
                if ($dir && $file && str_starts_with($file,$dir.DIRECTORY_SEPARATOR)) $allowed = true;
            }
            if (!$allowed || !is_file($file) || !is_readable($file)) {
                $messages[] = "⚠️ $name bulunamadı veya okunamadı.";
                continue;
            }
            $text = file_get_contents($file,false,null,0,self::LIMIT+1);
            if ($text === false || strlen($text)>self::LIMIT) {
                $messages[] = "⚠️ $name okunamadı veya 2 MB sınırını aşıyor.";
                continue;
            }
            $scan($text,$name);
        }
        foreach (['text'=>'text','custom_html'=>'content'] as $type=>$field) {
            foreach ((array)get_option('widget_'.$type,[]) as $id=>$widget) {
                if (is_array($widget) && is_string($widget[$field] ?? null)) {
                    $scan($widget[$field],"Bileşen $type-$id");
                }
            }
        }
        $response = wp_safe_remote_get(home_url('/'),['limit_response_size'=>self::LIMIT+1]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) {
            $messages[] = '⚠️ Ana sayfa okunamadı.';
        } else {
            $html = wp_remote_retrieve_body($response);
            if (strlen($html)>self::LIMIT) $messages[] = '⚠️ Ana sayfanın ilk 2 MB bölümü tarandı.';
            $scan(substr($html,0,self::LIMIT),'Ana sayfa');
        }
        return $messages ? implode(' ',array_unique($messages)) : 'Eski ETBİS karekodu bulunamadı.';
    }
}
