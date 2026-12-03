<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * ReleaseCenter（releases.pp.ua）更新日志客户端。
 *
 * 职责：带 TTL 缓存地拉取最新版本与历史日志，比较版本号，
 * 并把 Markdown 日志渲染为设置页可展示的 HTML。
 */
class AutoBackup_Release
{
    const API_BASE = 'https://releases.pp.ua/api/v1';
    const PROJECT_SLUG = 'typecho-autobackup';
    const CHANNEL = 'stable';
    const CACHE_TTL = 43200;
    const HISTORY_LIMIT = 100;
    const HTTP_CONNECT_TIMEOUT = 5;
    const HTTP_TIMEOUT = 15;
    const OPTION_NAME = 'AutoBackup_release_cache';

    /**
     * 按需刷新缓存：TTL 内直接返回缓存，过期后重新拉取；
     * 网络失败时沿用旧缓存，保证设置页与备份流程照常工作。
     *
     * @return array|null
     */
    public static function refresh()
    {
        $cache = self::loadCache();
        if (is_array($cache) && (Typecho_Date::time() - (int) $cache['checked_at']) < self::CACHE_TTL) {
            return $cache;
        }

        $latest = self::request('/projects/' . self::PROJECT_SLUG . '/latest?channel=' . self::CHANNEL);
        $history = self::request('/projects/' . self::PROJECT_SLUG . '/releases?limit=' . self::HISTORY_LIMIT);
        if ($latest === null && $history === null) {
            return $cache;
        }

        $cache = [
            'checked_at' => Typecho_Date::time(),
            'latest' => is_array($latest) ? $latest : null,
            'releases' => is_array($history) ? $history : [],
        ];
        self::saveCache($cache);
        return $cache;
    }

    /**
     * 从 Plugin.php 头部读取当前插件版本，保持单一事实源。
     *
     * @return string
     */
    public static function currentVersion()
    {
        static $version = null;
        if ($version === null) {
            $source = file_get_contents(dirname(__FILE__) . '/Plugin.php');
            preg_match('/@version\s+([0-9][0-9.]*)/', $source, $matches);
            $version = isset($matches[1]) ? $matches[1] : '0.0.0';
        }
        return $version;
    }

    /**
     * @param array|null $cache
     * @return array|null
     */
    public static function latestRelease($cache)
    {
        return is_array($cache) && isset($cache['latest']) && is_array($cache['latest'])
            ? $cache['latest']
            : null;
    }

    /**
     * 返回比当前版本更新的版本号；已是最新或数据缺失时返回 null。
     *
     * @param array|null $cache
     * @param string $currentVersion
     * @return string|null
     */
    public static function findNewerVersion($cache, $currentVersion)
    {
        $latest = self::latestRelease($cache);
        if ($latest === null || empty($latest['version'])) {
            return null;
        }
        $latestVersion = (string) $latest['version'];
        return self::compareVersion($latestVersion, $currentVersion) > 0 ? $latestVersion : null;
    }

    /**
     * 判断缓存中是否已经拿到版本数据。
     *
     * @param array|null $cache
     * @return bool
     */
    public static function hasData($cache)
    {
        return self::latestRelease($cache) !== null
            || (is_array($cache) && isset($cache['releases']) && count($cache['releases']) > 0);
    }

    /**
     * 渲染设置页公告区 HTML：新版本横幅、已是最新提示或同步中提示三选一。
     *
     * @param array|null $cache
     * @return string
     */
    public static function noticeHtml($cache)
    {
        $currentVersion = self::currentVersion();
        $newVersion = self::findNewerVersion($cache, $currentVersion);
        $currentVersionEscaped = htmlspecialchars($currentVersion, ENT_QUOTES, 'UTF-8');
        if ($newVersion !== null) {
            $newVersionEscaped = htmlspecialchars($newVersion, ENT_QUOTES, 'UTF-8');
            return '<div class="autobackup-update-banner" data-version="' . $newVersionEscaped . '">'
                . '<p>发现新版本 v' . $newVersionEscaped . '（当前版本 v' . $currentVersionEscaped . '）</p>'
                . '<div class="autobackup-update-actions">'
                . '<button type="button" class="autobackup-small-button autobackup-update-view">查看更新日志</button>'
                . '<a class="autobackup-small-button" href="https://github.com/benzBrake/AutoBackup/releases/tag/v' . $newVersionEscaped . '" target="_blank" rel="noopener noreferrer">前往下载</a>'
                . '<button type="button" class="autobackup-small-button autobackup-update-ignore">忽略此版本</button>'
                . '</div>'
                . '</div>';
        }
        if (self::hasData($cache)) {
            return '<p class="autobackup-promo">当前版本 v' . $currentVersionEscaped . ' 已是最新版本。</p>';
        }
        return '<p class="autobackup-promo autobackup-release-syncing"><span class="autobackup-spinner" aria-hidden="true"></span>版本信息同步中，正在获取最新公告…</p>';
    }

    /**
     * 三段式版本号逐段比较，段数补零对齐。
     *
     * @param string $left
     * @param string $right
     * @return int 左侧小返回 -1，相等返回 0，左侧大返回 1
     */
    public static function compareVersion($left, $right)
    {
        $leftParts = array_pad(explode('.', $left), 3, '0');
        $rightParts = array_pad(explode('.', $right), 3, '0');
        for ($i = 0; $i < 3; $i++) {
            $leftValue = (int) $leftParts[$i];
            $rightValue = (int) $rightParts[$i];
            if ($leftValue !== $rightValue) {
                return $leftValue < $rightValue ? -1 : 1;
            }
        }
        return 0;
    }

    /**
     * 渲染历史日志列表 HTML，按 API 返回顺序（发布时间倒序）输出。
     *
     * @param array|null $cache
     * @return string
     */
    public static function renderHistory($cache)
    {
        $releases = is_array($cache) && isset($cache['releases']) && is_array($cache['releases'])
            ? $cache['releases']
            : [];
        if (count($releases) === 0) {
            return '<p class="autobackup-release-empty autobackup-release-syncing"><span class="autobackup-spinner" aria-hidden="true"></span>正在同步更新日志…</p>';
        }

        $html = '';
        foreach ($releases as $release) {
            $version = htmlspecialchars((string) $release['version'], ENT_QUOTES, 'UTF-8');
            $title = isset($release['title']) && $release['title'] !== null && $release['title'] !== ''
                ? htmlspecialchars((string) $release['title'], ENT_QUOTES, 'UTF-8')
                : '';
            $published = isset($release['published_at']) && $release['published_at']
                ? date('Y-m-d', strtotime((string) $release['published_at']))
                : '';
            $html .= '<article class="autobackup-release-item">';
            $html .= '<h3><span class="autobackup-release-version">v' . $version . '</span>'
                . ($title !== '' ? ' ' . $title : '')
                . ($published !== '' ? ' <time class="autobackup-release-date">' . $published . '</time>' : '');
            $html .= '</h3>';
            $html .= self::renderChangelog($release);
            $html .= '</article>';
        }
        return $html;
    }

    /**
     * 按日志格式渲染正文：markdown 走内置轻量转换，html 直接输出服务端已清理的内容。
     *
     * @param array $release
     * @return string
     */
    public static function renderChangelog($release)
    {
        $format = isset($release['changelog_format']) ? (string) $release['changelog_format'] : 'markdown';
        $body = isset($release['changelog']) ? (string) $release['changelog'] : '';
        if ($format === 'html') {
            return $body;
        }

        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $body));
        $html = '';
        $inList = false;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                if ($inList) {
                    $html .= "</ul>\n";
                    $inList = false;
                }
                continue;
            }
            if (preg_match('/^(#{1,4})\s+(.*)$/', $line, $matches)) {
                if ($inList) {
                    $html .= "</ul>\n";
                    $inList = false;
                }
                $level = min(strlen($matches[1]) + 2, 6);
                $html .= '<h' . $level . '>' . self::renderInline($matches[2]) . '</h' . $level . ">\n";
            } elseif (preg_match('/^[-*]\s+(.*)$/', $line, $matches)) {
                if (!$inList) {
                    $html .= "<ul>\n";
                    $inList = true;
                }
                $html .= '<li>' . self::renderInline($matches[1]) . "</li>\n";
            } else {
                if ($inList) {
                    $html .= "</ul>\n";
                    $inList = false;
                }
                $html .= '<p>' . self::renderInline($line) . "</p>\n";
            }
        }
        if ($inList) {
            $html .= "</ul>\n";
        }
        return $html;
    }

    /**
     * 行内元素转换：先整体转义，再恢复受控标签。
     *
     * @param string $text
     * @return string
     */
    private static function renderInline($text)
    {
        $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
        $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text);
        $text = preg_replace(
            '/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/',
            '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>',
            $text
        );
        return $text;
    }

    /**
     * @return array|null
     */
    private static function loadCache()
    {
        $db = Typecho_Db::get();
        $row = $db->fetchRow($db->select('value')->from('table.options')->where('name = ?', self::OPTION_NAME));
        if (!$row) {
            return null;
        }
        $cache = unserialize($row['value']);
        return is_array($cache) && isset($cache['checked_at']) ? $cache : null;
    }

    /**
     * @param array $cache
     * @return void
     */
    private static function saveCache($cache)
    {
        $db = Typecho_Db::get();
        $value = serialize($cache);
        $row = $db->fetchRow($db->select('name')->from('table.options')->where('name = ?', self::OPTION_NAME));
        if ($row) {
            $db->query($db->update('table.options')->rows(['value' => $value])->where('name = ?', self::OPTION_NAME));
        } else {
            $db->query($db->insert('table.options')->rows([
                'name' => self::OPTION_NAME,
                'user' => '0',
                'value' => $value,
            ]));
        }
    }

    /**
     * @param string $path
     * @return array|null 失败时返回 null
     */
    private static function request($path)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $handle = curl_init(self::API_BASE . $path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => self::HTTP_CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::HTTP_TIMEOUT + 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($body === false || $status !== 200) {
            return null;
        }
        $json = json_decode($body, true);
        return is_array($json) && isset($json['data']) && is_array($json['data']) ? $json['data'] : null;
    }
}
