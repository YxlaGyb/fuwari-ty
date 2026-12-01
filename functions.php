<?php

require_once __DIR__ . '/modules/comment-util.php';

try {
    if (!\Typecho\Router::get('archives_list')) {
        \Utils\Helper::addRoute('archives_list', '/archives/', 'Widget_Archive', 'render', 'index');
    }
    foreach ([
        'feed_info_rss'    => '/rss/',
        'feed_info_atom'   => '/atom/',
        'favicon'          => '/favicon.ico',
        'apple_touch_icon' => '/apple-touch-icon.png',
    ] as $_route => $_path) {
        if (!\Typecho\Router::get($_route)) {
            \Utils\Helper::addRoute($_route, $_path, 'Widget_Archive', 'render', 'index');
        }
    }
    if (!\Typecho\Router::get('oauth_github')) {
        \Utils\Helper::addRoute('oauth_github', '/oauth/github/', 'Widget_Archive', 'render', 'index');
    }
} catch (\Throwable $e) {
    // ignore
}

if (!function_exists('themeInit')) {
    function themeInit($archive)
    {
        if ('archives_list' === $archive->parameter->type) {
            $archive->setThemeFile('archives.php');
        }
        if ('oauth_github' === $archive->parameter->type) {
            // GitHub OAuth 回调: 处理 code → 登录 → 跳回
            require_once __DIR__ . '/modules/comment-util.php';
            fuwari_comments_oauth($archive);
            exit;
        }
        if (in_array($archive->parameter->type, ['feed_info_rss', 'feed_info_atom'], true)) {
            $archive->setThemeFile('modules/feed-info.php');
        }

        /* 在 RSS/Atom 输出中补上站点图标，供只读 feed XML 的订阅器使用 */
        if (!empty($archive->parameter->isFeed)) {
            fuwari_bufferFeedIcon(fuwari_options());
        }

        /* 根目录图标：供 Folo/unavatar 等订阅器抓取 */
        if (in_array($archive->parameter->type, ['favicon', 'apple_touch_icon'], true)) {
            fuwari_serveIcon(
                fuwari_options(),
                'apple_touch_icon' === $archive->parameter->type ? 'apple-touch-icon' : 'favicon'
            );
        }
        // 路由首次写入数据库前，/favicon.ico 会落到 404，这里兜底
        if (404 == $archive->parameter->type) {
            $path = $archive->request->getPathInfo();
            if ('/favicon.ico' === $path) {
                fuwari_serveIcon(fuwari_options(), 'favicon');
            } elseif ('/apple-touch-icon.png' === $path) {
                fuwari_serveIcon(fuwari_options(), 'apple-touch-icon');
            }
        }

        /* 评论系统 AJAX / OAuth 端点 */
        require_once __DIR__ . '/modules/comment-util.php';
        fuwari_comments_dispatch($archive);

        /* AJAX 搜索: /search/[keyword]/?ajax=1 返回 JSON */
        if ($archive->is('search') && $archive->request->get('ajax') === '1') {
            header('Content-Type: application/json; charset=utf-8');

            $q = $archive->request->get('keywords', '');
            $like = '%' . str_replace(' ', '%', $q) . '%';
            $select = $archive->select()
                ->where('table.contents.type IN (?, ?)', 'post', 'page')
                ->where('table.contents.status = ?', 'publish')
                ->where("table.contents.password IS NULL OR table.contents.password = ''")
                ->where("table.contents.title LIKE ? OR table.contents.text LIKE ?", $like, $like);
            $archive->query($select);
            $terms = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $results = [];
            while ($archive->next()) {
                $title = $archive->title;
                $plain = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($archive->excerpt)));
                $titleHits = $bodyHits = 0;
                $firstPos = false;
                foreach ($terms as $term) {
                    if (mb_strpos($title, $term) !== false) $titleHits++;
                    if (($p = mb_strpos($plain, $term)) !== false) {
                        $bodyHits++;
                        if ($firstPos === false) $firstPos = $p;
                    }
                }
                // 命中率 = 标题、正文、仅正文命中置后
                $score = $titleHits * 1000 + $bodyHits;
                if ($score === 0) continue;
                // 以首个命中词为中心截取摘要，标题命中且无正文命中则取开头
                if ($firstPos === false) $firstPos = 0;
                $start = max(0, $firstPos - 45);
                $desc = mb_substr($plain, $start, 90);
                if ($start > 0) $desc = '…' . $desc;
                if ($start + 90 < mb_strlen($plain)) $desc .= '…';
                $results[] = [
                    'title'       => $title,
                    'permalink'   => $archive->permalink,
                    'description' => $desc,
                    'score'       => $score,
                ];
            }
            usort($results, fn($a, $b) => $b['score'] <=> $a['score']);
            $results = array_slice($results, 0, 13);
            echo json_encode(['hits' => $results, 'keyword' => $q], JSON_UNESCAPED_UNICODE);
            exit;
        }

        /* AJAX Reactions: ?reaction=1&cid=X&emoji=Y&action=add|remove 返回 JSON */
        if ($archive->request->get('reaction') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            $cid = (int)$archive->request->get('cid', 0);
            $emoji = (string)$archive->request->get('emoji', '');
            $action = $archive->request->get('action', 'add') === 'remove' ? 'remove' : 'add';
            if ($cid <= 0 || $emoji === '') {
                echo json_encode(['ok' => false]);
                exit;
            }
            $select = $archive->select()
                ->where('table.contents.type IN (?, ?)', 'post', 'page')
                ->where('table.contents.status = ?', 'publish')
                ->where('table.contents.cid = ?', $cid);
            $archive->query($select);
            if (!$archive->have()) {
                echo json_encode(['ok' => false]);
                exit;
            }
            $config = getReactionsConfig();
            if (!isset($config[$emoji])) {
                echo json_encode(['ok' => false]);
                exit;
            }
            $data = normalizeReactionCounts(@$archive->fields->reactions);
            $data[$emoji] = max(0, (int)($data[$emoji] ?? 0) + ($action === 'add' ? 1 : -1));
            // Widget_Archive 没有 setField（只在后台 EditTrait 里），直接写库
            // 存为 str 类型: Typecho 保存文章时对 str 原样透传，不会再叠加 json_encode 转义
            $json = str_replace("'", "''", json_encode($data, JSON_UNESCAPED_UNICODE));
            $db = \Typecho\Db::get();
            $db->query("INSERT INTO " . $db->getPrefix() . "fields (cid, name, type, str_value, int_value, float_value)
                VALUES ($cid, 'reactions', 'str', '$json', 0, 0)
                ON CONFLICT (cid, name)
                DO UPDATE SET type = 'str', str_value = EXCLUDED.str_value");
            echo json_encode(['ok' => true, 'emoji' => $emoji, 'count' => $data[$emoji]]);
            exit;
        }
    }
}

/* properties 翻译 */
if (!function_exists('__t')) {
    function __t(string $key, ...$args): string {
        static $strings = [];
        static $loaded = false;
        if (!$loaded) {
            $loaded = true;
            $lang = 'default';
            if (class_exists('Typecho\\Widget')) {
                try {
                    $opt = \Typecho\Widget::widget('Widget_Options');
                    if (!empty($opt->lang)) $lang = $opt->lang;
                } catch (\Exception $e) {}
            }
            $file = __DIR__ . '/i18n/' . $lang . '.properties';
            if (!file_exists($file)) {
                $file = __DIR__ . '/i18n/default.properties';
            }
            if (file_exists($file)) {
                $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#') continue;
                    $pos = strpos($line, '=');
                    if ($pos === false) continue;
                    $strings[trim(substr($line, 0, $pos))] = trim(substr($line, $pos + 1));
                }
            }
        }
        $text = $strings[$key] ?? $key;
        return empty($args) ? $text : vsprintf($text, $args);
    }
}


if (!function_exists('calcWordCount')) {
    function calcWordCount($content) {
        $text = strip_tags($content);
        $text = preg_replace('/\s+/', ' ', $text);
        $text = trim($text);
        $chineseChars = preg_match_all('/[\x{4e00}-\x{9fff}]/u', $text, $matches);
        $englishText = preg_replace('/[\x{4e00}-\x{9fff}]/u', '', $text);
        $englishWords = count(preg_split('/\s+/', trim($englishText))) - 1;
        if ($englishWords < 0) $englishWords = 0;
        return $chineseChars + $englishWords;
    }
}

if (!function_exists('calcReadingTime')) {
    function calcReadingTime($wordCount, $wpm = 200) {
        return max(1, (int)ceil($wordCount / $wpm));
    }
}

if (!function_exists('getTagsString')) {
    function getTagsString($tags) {
        if (empty($tags) || !is_array($tags)) return '';
        $names = array();
        foreach ($tags as $t) {
            if (is_array($t) && isset($t['name'])) $names[] = $t['name'];
            elseif (is_object($t) && isset($t->name)) $names[] = $t->name;
        }
        return implode(',', $names);
    }
}

/* Typecho 编辑器粘贴外链时常丢一个斜杠，如 https:/xxx */
if (!function_exists('getCoverUrl')) {
    function getCoverUrl($archive) {
        $cover = @$archive->fields->cover;
        if (!$cover) {
            $content = @$archive->content;
            if ($content && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $content, $m)) {
                $cover = $m[1];
            }
            if (!$cover) return '';
        }
        if (preg_match('#^https?:/#i', $cover) && !preg_match('#^https?://#i', $cover)) {
            $cover = preg_replace('#^https?:/#i', '$0/', $cover);
        }
        if (preg_match('#^https?://#i', $cover) || $cover[0] === '/') return $cover;
        $options = @$archive->options;
        if (!$options) return $cover;
        return \Typecho\Common::url($cover, $options->themeUrl);
    }
}
/* 站点级分享卡片图 banner；og:image 需要绝对 URL */
if (!function_exists('getOgImageUrl')) {
    function getOgImageUrl($options) {
        $src = @$options->bannerSrc;
        if (!$src) return '';
        if (preg_match('#^https?://#i', $src) || $src[0] === '/') return $src;
        return \Typecho\Common::url($src, $options->themeUrl);
    }
}

if (!function_exists('getFaviconUrl')) {
    function getFaviconUrl($options) {
        $src = trim((string)@$options->faviconSrc);
        if ($src === '') $src = 'assets/images/favicon-light-192.png';
        if (preg_match('#^https?:/#i', $src) && !preg_match('#^https?://#i', $src)) {
            $src = preg_replace('#^https?:/#i', '$0/', $src);
        }
        if (preg_match('#^(https?:)?//#i', $src) || $src[0] === '/') return $src;
        return \Typecho\Common::url($src, $options->themeUrl);
    }
}

if (!function_exists('getAppleTouchIconUrl')) {
    // Apple touch icon / manifest 需要方形位图；自定义图标不是 PNG 时退回默认 PNG
    function getAppleTouchIconUrl($options) {
        $src = trim((string)@$options->faviconSrc);
        if ($src !== '' && preg_match('#\.png(\?|#|$)#i', $src)) {
            return getFaviconUrl($options);
        }
        return \Typecho\Common::url('assets/images/favicon-light-192.png', $options->themeUrl);
    }
}

if (!function_exists('fuwari_serveIcon')) {
    /**
     * 输出站点根目录图标（/favicon.ico、/apple-touch-icon.png）。
     * 自定义图标是外链时 302 过去，是主题内文件则直接输出。
     */
    function fuwari_serveIcon($options, string $kind = 'favicon') {
        $src = trim((string)@$options->faviconSrc);

        if ($kind === 'apple-touch-icon') {
            if ($src === '' || !preg_match('#\.png(\?|#|$)#i', $src)) {
                $src = 'assets/images/favicon-light-192.png';
            }
        } elseif ($src === '') {
            // 默认用 PNG 而不是 ICO：Folo 经 webp.se 取图标时不识别
            // image/x-icon / image/vnd.microsoft.icon 这两种 MIME。
            $src = 'assets/images/favicon-light-192.png';
        }

        // 兼容后台填写 https:/example.com 这类少一个斜杠的 URL
        if (preg_match('#^https?:/#i', $src) && !preg_match('#^https?://#i', $src)) {
            $src = preg_replace('#^https?:/#i', '$0/', $src);
        }

        // 外链直接跳转，让 unavatar / 浏览器去原地址取
        if (preg_match('#^(https?:)?//#i', $src)) {
            $target = strpos($src, '//') === 0 ? 'https:' . $src : $src;
            header('Location: ' . str_replace(["\r", "\n"], '', $target), true, 302);
            header('Cache-Control: public, max-age=86400');
            exit;
        }

        // 本地路径去掉 ?v=... / #hash 之后再定位文件
        $fileSrc = preg_replace('/[?#].*$/', '', $src);
        if ($fileSrc === '') {
            http_response_code(404);
            exit;
        }
        $file = $fileSrc[0] === '/'
            ? __TYPECHO_ROOT_DIR__ . $fileSrc
            : __DIR__ . '/' . ltrim($fileSrc, '/');

        $mimes = [
            'png'  => 'image/png',
            'ico'  => 'image/x-icon',
            'svg'  => 'image/svg+xml',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
        ];
        $real = realpath($file);
        $themeRoot = rtrim((string)realpath(__DIR__), '/\\') . DIRECTORY_SEPARATOR;
        $siteRoot = rtrim((string)realpath(__TYPECHO_ROOT_DIR__), '/\\') . DIRECTORY_SEPARATOR;
        $ext = $real ? strtolower(pathinfo($real, PATHINFO_EXTENSION)) : '';

        if (
            !$real || !is_file($real) || !isset($mimes[$ext]) ||
            (strpos($real, $themeRoot) !== 0 && strpos($real, $siteRoot) !== 0)
        ) {
            http_response_code(404);
            exit;
        }

        header('Content-Type: ' . $mimes[$ext]);
        header('Content-Length: ' . filesize($real));
        header('Cache-Control: public, max-age=86400');
        readfile($real);
        exit;
    }
}

if (!function_exists('fuwari_bufferFeedIcon')) {
    // Feed 请求会先实例化 Archive，themeInit 因此会执行；
    // 在这里缓冲输出，给只读 XML 的订阅器补上 <image>/<icon>。
    function fuwari_bufferFeedIcon($options) {
        ob_start(function ($content) use ($options) {
            return fuwari_injectFeedIcon($content, $options);
        });
    }
}

if (!function_exists('fuwari_injectFeedIcon')) {
    function fuwari_injectFeedIcon($content, $options) {
        if (!is_string($content) || $content === '') return $content;

        $iconUrl = getAppleTouchIconUrl($options);
        if ($iconUrl === '') return $content;
        if ($iconUrl[0] === '/' && strpos($iconUrl, '//') !== 0) {
            $iconUrl = rtrim($options->siteUrl, '/') . $iconUrl;
        }

        $url = htmlspecialchars($iconUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars((string)$options->title, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $link = htmlspecialchars(rtrim($options->siteUrl, '/') . '/', ENT_XML1 | ENT_QUOTES, 'UTF-8');

        // RSS 2.0
        if (strpos($content, '<rss') !== false && strpos($content, '<image>') === false) {
            $image = '<image>' . "\n"
                . '<url>' . $url . '</url>' . "\n"
                . '<title>' . $title . '</title>' . "\n"
                . '<link>' . $link . '</link>' . "\n"
                . '</image>' . "\n";
            $pos = strpos($content, '</channel>');
            if ($pos !== false) {
                $content = substr_replace($content, $image, $pos, 0);
            }
            return $content;
        }

        // Atom 1.0
        if (strpos($content, '<feed') !== false && strpos($content, '<icon>') === false) {
            $icon = '<icon>' . $url . '</icon>' . "\n"
                . '<logo>' . $url . '</logo>' . "\n";
            $pos = strpos($content, '<entry>');
            if ($pos === false) $pos = strpos($content, '</feed>');
            if ($pos !== false) {
                $content = substr_replace($content, $icon, $pos, 0);
            }
        }

        return $content;
    }
}

/* ---- 浏览量 ---- */
// 存储于 typecho_fields 表（custom field），type=int，后台"自定义字段"面板可直接改数值；
// 每篇正文页渲染时 countViews 原子 +1（post.php 调用，post-meta 只读不增）。
// 注意：前台是 Widget_Archive，既没有后台 EditTrait 的 incrIntField/setField，
// 也不对外暴露 protected 的 db 属性（$archive->db 取到 null 曾导致自增静默失败），
// 这里用 \Typecho\Db::get() 直连，原生 SQL 原子自增：字段不存在则建 int 类型并置 1，存在则 +1。
// 防重复：前端 swup 会预取页面内所有站内链接（打开一篇文章时其它文章也被请求），
// 用 cookie 记录同一浏览器 1 小时内已计数的文章，命中则不再 +1。
if (!function_exists('getPostViews')) {
    function getPostViews($archive) {
        $v = @$archive->fields->views;
        return is_numeric($v) ? (int)$v : 0;
    }
}

if (!function_exists('fuwari_views_should_count')) {
    function fuwari_views_should_count($cid) {
        $now = time();
        $seen = json_decode((string)($_COOKIE['fuwari_views'] ?? '{}'), true);
        if (!is_array($seen)) $seen = [];
        foreach ($seen as $k => $t) {
            if ($now - (int)$t > 3600) unset($seen[$k]);
        }
        if (isset($seen[$cid])) return false;
        if (count($seen) >= 100) {
            asort($seen);
            $seen = array_slice($seen, -50, null, true);
        }
        $seen[$cid] = $now;
        @setcookie('fuwari_views', json_encode($seen), $now + 86400 * 30, '/', '', false, true);
        return true;
    }
}

if (!function_exists('countViews')) {
    function countViews($archive) {
        if (!defined('_fuwari_counted_')) {
            define('_fuwari_counted_', true);
            try {
                $cid = (int)$archive->cid;
                if (!fuwari_views_should_count($cid)) return;
                $db = \Typecho\Db::get();
                $db->query("INSERT INTO " . $db->getPrefix() . "fields (cid, name, type, str_value, int_value, float_value)
                    VALUES ($cid, 'views', 'int', NULL, 1, 0)
                    ON CONFLICT (cid, name)
                    DO UPDATE SET int_value = " . $db->getPrefix() . "fields.int_value + 1");
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }
}

/* ---- Reactions ---- */
if (!function_exists('getReactionsConfig')) {
    // 解析后台配置：每行一个表态；emoji 原样 / < 开头视为 SVG / http(s):// 或 / 开头视为图片 URL
    function getReactionsConfig($options = null) {
        if ($options === null) {
            $options = \Typecho\Widget::widget('Widget_Options');
        }
        $raw = trim((string)($options->reactionsList ?? ''));
        if ($raw === '') $raw = "👍\n❤️\n🚀\n👀\n👾\n🎉"; // 未保存配置时回退默认
        $config = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $config['r' . count($config)] = getReactionDisplay($line);
        }
        return $config;
    }
}

if (!function_exists('getReactionDisplay')) {
    function getReactionDisplay($line) {
        if ($line[0] === '<') return ['type' => 'svg', 'value' => $line];
        if (preg_match('#^https?://#i', $line) || $line[0] === '/') {
            return ['type' => 'img', 'value' => $line];
        }
        // 含 . 或 / 视为相对路径图片（如 assets/images/x.png），否则按 emoji 文本
        if (preg_match('#[./]#', $line)) {
            $options = \Typecho\Widget::widget('Widget_Options');
            return ['type' => 'img', 'value' => \Typecho\Common::url($line, $options->themeUrl)];
        }
        return ['type' => 'text', 'value' => $line];
    }
}

/* 读取端统一归一化：兼容 str 存储的 JSON 文本、面板手改的历史脏数据（多层转义逐层解码） */
if (!function_exists('normalizeReactionCounts')) {
    function normalizeReactionCounts($v) {
        if (is_array($v)) return $v;
        $v = (string)$v;
        while (is_string($v)) {
            $d = json_decode($v, true);
            if (is_array($d)) return $d;
            if (json_last_error() !== JSON_ERROR_NONE || !is_string($d)) return [];
            $v = $d;
        }
        return [];
    }
}

if (!function_exists('getReactionCounts')) {
    function getReactionCounts($archive) {
        return normalizeReactionCounts(@$archive->fields->reactions);
    }
}

/* 后台文章编辑页：封面图字段（保存为 fields[cover]，getCoverUrl 读取）*/
if (!function_exists('themePostFields')) {
    function themePostFields($layout) {
        $Text = 'Typecho\Widget\Helper\Form\Element\Text';
        $cover = new $Text('cover', null, '', '封面图 URL', '留空则自动使用正文第一张图片，支持外链或相对路径');
        $layout->addItem($cover);
        $Checkbox = 'Typecho\Widget\Helper\Form\Element\Checkbox';
        $disable = new $Checkbox('reactionsDisable', ['1' => '在本页禁用表态'], [],
            'Reactions 表态', '勾选后此文章/页面不显示表态区');
        // Checkbox 默认 name 是 fields[reactionsDisable][]（数组），保存时会被按 json 类型写入；
        // 改成字符串 name，与手写字段 str 语义一致，读取端 !empty() 判断不受影响。
        foreach ($disable->inputs as $_inp) {
            $_inp->setAttribute('name', 'fields[reactionsDisable]');
        }
        $layout->addItem($disable);
        /* reactions 存于 str 自定义字段，后台面板可见可直接编辑 JSON；写库在 themeInit 的表态 AJAX 里 */
    }
}

/* 页面编辑页：同上，防止保存时面板删除 reactions 字段 */
if (!function_exists('themePageFields')) {
    function themePageFields($layout) {
        themePostFields($layout);
    }
}

/* 后台主题配置面板 */
if (!function_exists('themeConfig')) {
    function themeConfig($form) {
        $Text = 'Typecho\Widget\Helper\Form\Element\Text';
        $Textarea = 'Typecho\Widget\Helper\Form\Element\Textarea';
        $Select = 'Typecho\Widget\Helper\Form\Element\Select';
        $Checkbox = 'Typecho\Widget\Helper\Form\Element\Checkbox';
        $Layout = 'Typecho\Widget\Helper\Layout';

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.general')));

        $form->addInput(new $Select('lang', [
            ''       => '简体中文',
            'en'     => 'English',
            'zh_TW'  => '繁體中文',
            'es'     => 'Español',
        ], '', __t('settings.siteLanguage'), __t('settings.siteLanguage.desc')));

        $form->addInput(new $Text('faviconSrc', null, 'assets/images/favicon-light-192.png',
            __t('settings.faviconSrc'), __t('settings.faviconSrc.desc')));

        $form->addInput(new $Text('themeColorHue', null, '250',
            __t('settings.themeColorHue'), __t('settings.themeColorHue.desc')));
        $form->addInput(new $Checkbox('themeColorFixed', ['1' => __t('settings.themeColorFixed.label')], [],
            __t('settings.themeColorFixed'), __t('settings.themeColorFixed.desc')));

        $form->addInput(new $Select('bannerMode', [
            'banner'     => __t('settings.bannerMode.banner'),
            'fullscreen' => __t('settings.bannerMode.fullscreen'),
            'hidden'     => __t('settings.bannerMode.hidden'),
        ], 'banner', __t('settings.bannerMode'), __t('settings.bannerMode.desc')));
        $form->addInput(new $Text('bannerSrc', null, 'assets/images/demo-banner.png',
            __t('settings.bannerSrc'), __t('settings.bannerSrc.desc')));
        $form->addInput(new $Select('bannerPosition', [
            'center' => __t('settings.bannerPosition.center'),
            'top'    => __t('settings.bannerPosition.top'),
            'bottom' => __t('settings.bannerPosition.bottom'),
        ], 'center', __t('settings.bannerPosition'), __t('settings.bannerPosition.desc')));
        $form->addInput(new $Checkbox('bannerCreditEnable', ['1' => __t('settings.bannerCreditEnable.label')], [],
            __t('settings.bannerCreditEnable'), __t('settings.bannerCreditEnable.desc')));
        $form->addInput(new $Text('bannerCreditText', null, '',
            __t('settings.bannerCreditText'), __t('settings.bannerCreditText.desc')));
        $form->addInput(new $Text('bannerCreditUrl', null, '',
            __t('settings.bannerCreditUrl'), __t('settings.bannerCreditUrl.desc')));
        $form->addInput(new $Checkbox('tocEnable', ['1' => __t('settings.tocEnable.label')], ['1'],
            __t('settings.tocEnable'), __t('settings.tocEnable.desc')));

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.style')));

        $form->addInput(new $Select('colorScheme', [
            'auto'  => __t('settings.colorScheme.auto'),
            'dark'  => __t('settings.colorScheme.dark'),
            'light' => __t('settings.colorScheme.light'),
        ], 'auto', __t('settings.colorScheme'), __t('settings.colorScheme.desc')));
        $form->addInput(new $Checkbox('enableChangeColorScheme', ['1' => __t('settings.enableChangeColorScheme.label')], ['1'],
            __t('settings.enableChangeColorScheme'), __t('settings.enableChangeColorScheme.desc')));

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.sidebar')));

        $form->addInput(new $Checkbox('widgetCategories', ['1' => __t('settings.widgetCategories.label')], ['1'],
            __t('settings.widgetCategories'), __t('settings.widgetCategories.desc')));
        $form->addInput(new $Checkbox('widgetTags', ['1' => __t('settings.widgetTags.label')], ['1'],
            __t('settings.widgetTags'), __t('settings.widgetTags.desc')));
        $form->addInput(new $Checkbox('widgetCustomHtml', ['1' => __t('settings.widgetCustomHtml.label')], [],
            __t('settings.widgetCustomHtml'), __t('settings.widgetCustomHtml.desc')));
        $form->addInput(new $Textarea('widgetCustomContent', null, '',
            __t('settings.widgetCustomContent'), __t('settings.widgetCustomContent.desc')));

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.profile')));

        $form->addInput(new $Text('authorName', null, 'Lorem Ipsum',
            __t('settings.authorName'), __t('settings.authorName.desc')));
        $form->addInput(new $Textarea('authorBio', null, 'Lorem ipsum dolor sit amet, consectetur adipiscing elit.',
            __t('settings.authorBio'), __t('settings.authorBio.desc')));
        $form->addInput(new $Text('authorAvatar', null, 'assets/images/demo-avatar.png',
            __t('settings.authorAvatar'), __t('settings.authorAvatar.desc')));
        $form->addInput(new $Text('authorUrl', null, '/',
            __t('settings.authorUrl'), __t('settings.authorUrl.desc')));
        $form->addInput(new $Textarea('socialLinks', null, '',
            __t('settings.socialLinks'), __t('settings.socialLinks.desc')));

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.post')));

        $form->addInput(new $Checkbox('postLicenseEnable', ['1' => __t('settings.postLicenseEnable.label')], ['1'],
            __t('settings.postLicenseEnable'), __t('settings.postLicenseEnable.desc')));
        $form->addInput(new $Text('postLicenseName', null, 'CC BY-NC-SA 4.0',
            __t('settings.postLicenseName'), __t('settings.postLicenseName.desc')));
        $form->addInput(new $Text('postLicenseUrl', null, 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
            __t('settings.postLicenseUrl'), __t('settings.postLicenseUrl.desc')));
        $form->addInput(new $Select('contentSize', [
            'prose-base' => __t('settings.contentSize.default'),
            'prose-sm'   => __t('settings.contentSize.small'),
            'prose-lg'   => __t('settings.contentSize.large'),
        ], 'prose-base', __t('settings.contentSize'), __t('settings.contentSize.desc')));
        $form->addInput(new $Select('contentTheme', [
            ''       => __t('settings.contentTheme.default'),
            'boring' => __t('settings.contentTheme.boring'),
        ], '', __t('settings.contentTheme'), __t('settings.contentTheme.desc')));
        $form->addInput(new $Textarea('reactionsList', null,
            "👍\n❤️\n🚀\n👀\n😂\n🎉",
            __t('settings.reactionsList'), __t('settings.reactionsList.desc')));
        $form->addInput(new $Text('commentPerPage', null, '8',
            __t('settings.commentPerPage'), __t('settings.commentPerPage.desc')));

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.comments')));

        $form->addInput(new $Checkbox('commentsRequireLogin', ['1' => __t('settings.commentsRequireLogin.label')], [1],
            __t('settings.commentsRequireLogin'), __t('settings.commentsRequireLogin.desc')));

        $form->addInput(new $Text('githubClientId', null, '',
            __t('settings.githubClientId'), __t('settings.githubClientId.desc')));
        $form->addInput(new $Text('githubClientSecret', null, '',
            __t('settings.githubClientSecret'), __t('settings.githubClientSecret.desc')));
        $form->addInput(new $Text('githubRedirectUrl', null, '',
            __t('settings.githubRedirectUrl'), __t('settings.githubRedirectUrl.desc')));
        $form->addItem((new $Layout('p', ['style' => 'margin:0.5em 0 1em;padding:8px 12px;background:var(--btn-regular-bg);border-radius:8px;color:var(--btn-content);font-size:0.9em']))
            ->html(__t('settings.githubCallbackInfo') . ' <code>' . htmlspecialchars(fuwari_gh_redirect(\Typecho\Widget::widget('Widget_Options'))) . '</code>'));

        $form->addItem((new $Layout('h3', ['style' => 'margin:1.5em 0 0.5em;color:var(--primary)']))
            ->html(__t('settings.group.icp')));

        $form->addInput(new $Text('icpText', null, '',
            __t('settings.icpText'), __t('settings.icpText.desc')));
        $form->addInput(new $Text('icpLink', null, '',
            __t('settings.icpLink'), __t('settings.icpLink.desc')));
        $form->addInput(new $Text('gonganText', null, '',
            __t('settings.gonganText'), __t('settings.gonganText.desc')));
        $form->addInput(new $Text('gonganLink', null, '',
            __t('settings.gonganLink'), __t('settings.gonganLink.desc')));
    }
}
