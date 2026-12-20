<?php
/**
 * Copyright © Folix. All rights reserved.
 */
declare(strict_types=1);

namespace Folix\BannerImg\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Psr\Log\LoggerInterface;

/**
 * 按需生成 WebP 副本
 *
 * 后台上传口硬编码只收 jpg/jpeg/gif/png，客户交不了 WebP，故在服务端转换。
 * 产物与原文件同目录同名 + .webp 后缀（x.jpg → x.jpg.webp），这样：
 * - 不覆盖原文件，任何失败都能原样退回 JPEG/PNG，页面不可能出现破图
 * - 用原文件 mtime 判过期，后台重新保存后旧副本自动失效重建
 * - 不与客户可能自己上传的 x.webp 撞名
 *
 * 并发保护：非阻塞 flock。抢不到锁说明别的进程正在转，本次直接返回 null
 * 走原图，宁可这一屏没优化，也不能让一次页面渲染卡在图片转换上。
 *
 * 地址来源不可信，必须校验：编辑器 Insert Image 会把 URL 写成 .renditions/…
 * （见 sourceUrl()），那是派生目录而不是源头，被整段清掉时模块不会按需重建。
 * 这类地址一律先探文件在不在，不在且母图在就退回母图。
 *
 * 锁文件放 var/tmp 而不是产物旁边：写在 pub/media 里会永久留下 0 字节的
 * x.jpg.webp.lock，污染媒体目录（媒体同步、备份、目录遍历都会带上它），
 * 并且能被外部直接请求到。用产物路径的 sha1 命名，用完即删。
 *
 * 两个进程因锁删除竞态而同时转换同一张图是无害的：各自写 PID 唯一的 .tmp，
 * 再经 rename() 原子替换，内容一致，不会出现半截文件。
 */
class WebpGenerator
{
    /**
     * 实测（线上真实 Banner 2560×530）q85 = 206 KB，仍小于 JPEG q80 的 296 KB，
     * 画质档却更高——这正是「体积小」与「画质高」不冲突的依据。
     */
    private const QUALITY = 85;

    /**
     * libwebp 压缩 effort。6 压得最小但 CPU 开销数倍，按需生成场景取 4
     */
    private const METHOD = '4';

    /**
     * 超过此体积的源文件不转：避免单次渲染被超大图的解码拖死
     */
    private const MAX_SOURCE_BYTES = 8388608;

    /**
     * 只转这几种。gif 排除（多帧），webp/avif 排除（已是现代格式，无收益）
     */
    private const SOURCE_EXTENSIONS = ['jpg' => true, 'jpeg' => true, 'png' => true];

    /**
     * MediaGalleryRenditions 的产物目录前缀（模块常量 RENDITIONS_DIRECTORY_NAME
     * 是 '.renditions'，拼进路径后带一层斜杠）
     */
    private const RENDITIONS_PREFIX = '.renditions/';

    /**
     * @var string|null
     */
    private $mediaRoot;

    /**
     * 锁文件目录（var/tmp），解析不出来时退回系统临时目录
     *
     * @var string
     */
    private $lockDir;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * 同一请求内同一 URL 会被多个 slide 引用，缓存结果避免重复 stat 与转换
     *
     * @var array
     */
    private $memo = [];

    /**
     * sourceUrl() 的结果缓存：一次首页渲染里同一个派生地址会被 img 与 webp 各问一遍
     *
     * @var array
     */
    private $realign = [];

    /**
     * @param DirectoryList $directoryList
     * @param LoggerInterface $logger
     */
    public function __construct(DirectoryList $directoryList, LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->lockDir = sys_get_temp_dir();
        try {
            $this->mediaRoot = rtrim($directoryList->getPath(DirectoryList::MEDIA), '/');
            $tmp = rtrim($directoryList->getPath(DirectoryList::TMP), '/');
            if (is_dir($tmp) && is_writable($tmp)) {
                $this->lockDir = $tmp;
            }
        } catch (\Exception $e) {
            // pub/media 解析不出来（配置异常），整个功能静默关闭
            $this->mediaRoot = null;
        }
    }

    /**
     * 传入媒体 URL，返回可直接引用的 WebP URL；任何不适合转换的情况返回 null
     *
     * @param string|null $url
     * @return string|null
     */
    public function forUrl(?string $url): ?string
    {
        if ($this->mediaRoot === null || $url === null || $url === '') {
            return null;
        }
        if (array_key_exists($url, $this->memo)) {
            return $this->memo[$url];
        }
        $this->memo[$url] = $this->resolve($url);

        return $this->memo[$url];
    }

    /**
     * 把 URL 里 /media/ 之后的部分取出来，限制在 pub/media 内且必须还是张图片
     *
     * @param string $url
     * @return string|null
     */
    private function mediaRelative(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return null;
        }
        $marker = '/media/';
        $pos = strpos($path, $marker);
        if ($pos === false) {
            return null;
        }
        $relative = substr($path, $pos + strlen($marker));
        if ($relative === '' || strpos($relative, '..') !== false) {
            return null;
        }
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!isset(self::SOURCE_EXTENSIONS[$extension])) {
            return null;
        }

        return $relative;
    }

    /**
     * 把内容里写死的 .renditions 派生地址退回母图地址
     *
     * PageBuilder/CMS 里的 tile 图片是后台点 Insert Image 插进来的，那一刻
     * Magento\MediaGalleryRenditions\Plugin\SetRenditionPath 会把写进内容的路径改成
     * .renditions/<原相对路径>，之后这个字符串就永久固化在 cms_block.content 里。
     * 而 .renditions 是派生物：只在模块自己的批量任务（配置变更、资源删除）里重建，
     * 请求时不会补 —— 与产品图的 cache 目录不同，那里 nginx 会落到 get.php 现生成，
     * 这里只会走到 MediaStorage\App\Media 的 setPlaceholderImage()，返回 200 的占位灰图。
     * 所以派生文件一旦缺失（目录被清、媒体只同步了一半、renditions 开关后来才打开），
     * 光靠前端 JS 兜不住：原图也 404/灰图。
     *
     * 退回条件卡得很死，避免把好端端的地址改坏：只有「派生文件确实不在」且
     * 「母图确实在」才改；两个都不在时保持原样（改了同样取不到，还多一次 302 面）。
     * 非 .renditions 地址（wysiwyg 母图、banner）在第一次 strpos 就返回，不产生 stat。
     *
     * @param string $url
     * @return string 能退回则返回母图 URL，否则原样返回
     */
    public function sourceUrl(string $url): string
    {
        if ($this->mediaRoot === null || $url === '') {
            return $url;
        }
        if (isset($this->realign[$url])) {
            return $this->realign[$url];
        }
        $this->realign[$url] = $this->realignUrl($url);

        return $this->realign[$url];
    }

    /**
     * sourceUrl 的实现，只做一次 URL 解析与至多两次 stat
     *
     * @param string $url
     * @return string
     */
    private function realignUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || strpos($path, self::RENDITIONS_PREFIX) === false) {
            return $url;
        }
        $marker = '/media/';
        $at = strpos($path, $marker);
        if ($at === false) {
            return $url;
        }
        $relative = substr($path, $at + strlen($marker));
        if ($relative === '' || strpos($relative, '..') !== false) {
            return $url;
        }
        if (strpos($relative, self::RENDITIONS_PREFIX) !== 0) {
            return $url;
        }
        if ($this->existsNonEmpty($this->mediaRoot . '/' . $relative)) {
            // 派生文件在，就按内容里写的地址取：它已经被模块按配置的宽高上限压过
            //（实测母图 2048×1940/2550KB 对应 rendition 1000×947/1125KB），换母图是倒退
            return $url;
        }
        $base = substr($relative, strlen(self::RENDITIONS_PREFIX));
        if ($base === '' || !$this->existsNonEmpty($this->mediaRoot . '/' . $base)) {
            return $url;
        }
        // 整段 /media/<relative> 是 path 的原文子串，按长度精确 splice，
        // 不能只替前缀——相对路径里还可能再出现 .renditions/。query 与 fragment 不动
        $needle = $marker . $relative;
        $pos = strpos($url, $needle);
        if ($pos === false) {
            return $url;
        }

        return substr($url, 0, $pos) . $marker . $base . substr($url, $pos + strlen($needle));
    }

    /**
     * 媒体同步/上传中断留下的 0 字节文件，对取图而言等于不存在
     *
     * @param string $file
     * @return bool
     */
    private function existsNonEmpty(string $file): bool
    {
        return is_file($file) && filesize($file) > 0;
    }

    /**
     * 只做映射与生成，供 forUrl 缓存、也供 CLI 预热直接调用
     *
     * 进来的地址先过 sourceUrl()，因此产物永远落在真正存在的那个文件旁边：
     * 派生文件在就落在 .renditions 里，不在就落在母图旁边，不会生成一个
     * 指向已删除文件的 webp。
     *
     * @param string $url
     * @return string|null
     */
    private function resolve(string $url): ?string
    {
        $url = $this->sourceUrl($url);
        $relative = $this->mediaRelative($url);
        if ($relative === null) {
            return null;
        }

        $source = $this->mediaRoot . '/' . $relative;
        $target = $source . '.webp';

        // 已有且不比源文件旧，直接用，不再碰编码器。
        // 源文件已不在时不拿 false 参与大小比较，直接沿用现存副本。
        $sourceTime = is_file($source) ? @filemtime($source) : false;
        $targetTime = is_file($target) ? @filemtime($target) : false;
        if ($targetTime !== false && $targetTime > 0
            && ($sourceTime === false || $targetTime >= $sourceTime)
        ) {
            return $this->buildUrl($url);
        }

        if (!is_file($source) || !is_readable($source)) {
            return null;
        }
        if (filesize($source) > self::MAX_SOURCE_BYTES) {
            return null;
        }
        $dir = dirname($target);
        if (!is_dir($dir) || !is_writable($dir)) {
            return null;
        }
        if (!$this->generateLocked($source, $target)) {
            return null;
        }

        return $this->buildUrl($url);
    }

    /**
     * 在 URL 的 path 末尾拼 .webp，保留 query 与 fragment
     *
     * 必须找的是 path 在 URL 中的结束位置，而不是 parse_url 得到的 path 内部下标
     * —— 两者对绝对 URL 完全不可比，否则 ?v=1 会被拼到后缀后面。
     *
     * @param string $url
     * @return string
     */
    private function buildUrl(string $url): string
    {
        $end = strlen($url);
        foreach (['?', '#'] as $delimiter) {
            $at = strpos($url, $delimiter);
            if ($at !== false && $at < $end) {
                $end = $at;
            }
        }

        return substr($url, 0, $end) . '.webp' . substr($url, $end);
    }

    /**
     * 带非阻塞锁的生成：抢不到锁或转换失败都返回 false
     *
     * @param string $source
     * @param string $target
     * @return bool
     */
    private function generateLocked(string $source, string $target): bool
    {
        $lockFile = $this->lockDir . '/folix-webp-' . sha1($target) . '.lock';
        $lockHandle = @fopen($lockFile, 'c');
        if ($lockHandle === false) {
            return false;
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);

            return false;
        }

        try {
            $temp = $target . '.' . getmypid() . '.tmp';
            if (!$this->convert($source, $temp)) {
                @unlink($temp);

                return false;
            }
            // 转完反而更大（极少数像素图会这样），丢掉，用原图
            if (filesize($temp) >= filesize($source)) {
                @unlink($temp);

                return false;
            }
            @chmod($temp, 0664);
            if (!@rename($temp, $target)) {
                @unlink($temp);

                return false;
            }

            return true;
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
            @unlink($lockFile);
        }
    }

    /**
     * Imagick 优先，GD 兜底；两者都不可用则放弃
     *
     * @param string $source
     * @param string $target
     * @return bool
     */
    private function convert(string $source, string $target): bool
    {
        if (extension_loaded('imagick')) {
            try {
                $image = new \Imagick();
                $image->readImage($source);
                if ($image->getNumberImages() > 1) {
                    $image->clear();
                    $image->destroy();

                    return false;
                }
                $image->setImageFormat('webp');
                $image->setImageCompressionQuality(self::QUALITY);
                $image->setOption('quality', (string) self::QUALITY);
                $image->setOption('method', self::METHOD);
                $image->stripImage();
                $image->writeImage($target);
                $image->clear();
                $image->destroy();
                if (is_file($target)) {
                    return true;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Folix WebP Imagick failed: ' . $e->getMessage(), ['source' => $source]);
            }
        }

        if (function_exists('imagewebp') && function_exists('imagecreatefromstring')) {
            try {
                $raw = @file_get_contents($source);
                if ($raw === false) {
                    return false;
                }
                $image = @imagecreatefromstring($raw);
                if (!$image) {
                    return false;
                }
                $written = imagewebp($image, $target, self::QUALITY);
                imagedestroy($image);

                return $written && is_file($target);
            } catch (\Throwable $e) {
                $this->logger->warning('Folix WebP GD failed: ' . $e->getMessage(), ['source' => $source]);
            }
        }

        return false;
    }
}
