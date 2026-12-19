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
     * 只做映射与生成，供 forUrl 缓存、也供 CLI 预热直接调用
     *
     * @param string $url
     * @return string|null
     */
    private function resolve(string $url): ?string
    {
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
