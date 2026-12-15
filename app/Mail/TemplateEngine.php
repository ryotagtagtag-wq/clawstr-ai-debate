<?php

declare(strict_types=1);

namespace App\Mail;

use App\Core\App;

/**
 * メールテンプレートレンダラー。
 * PHP テンプレートファイルを変数付きで評価しHTML文字列を返す。
 */
class TemplateEngine
{
    private string $templatesDir;
    private App $app;

    public function __construct(string $templatesDir)
    {
        $this->templatesDir = $templatesDir;
        $this->app = App::instance();
    }

    public function render(string $name, array $vars = []): string
    {
        $path = $this->templatesDir.'/'.$name.'.php';
        if (!is_file($path)) {
            return 'Template not found: '.$name;
        }
        extract($vars, EXTR_SKIP);
        $app = $this->app;
        $cfg = $app->config->all();
        ob_start();
        require $path;
        return (string) ob_get_clean();
    }
}
