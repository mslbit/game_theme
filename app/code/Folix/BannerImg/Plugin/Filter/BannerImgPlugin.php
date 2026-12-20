<?php
/**
 * Copyright © Folix. All rights reserved.
 */
declare(strict_types=1);

namespace Folix\BannerImg\Plugin\Filter;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Folix\BannerImg\Model\WebpGenerator;
use Magento\Framework\Filter\Template;
use Psr\Log\LoggerInterface;

/**
 * 服务端接管 PageBuilder 背景图渲染：<img> 取代 background-image
 *
 * 挂在 Magento\Framework\Filter\Template::filter() 之后。PageBuilder 官方
 * 插件 convertBackgroundImages（Magento\PageBuilder\Plugin\Filter\TemplatePlugin）
 * 同挂该类型，after 插件逆序执行 → 本插件在它之后运行，能看到并清理它的产物。
 * 输出到浏览器的 HTML 直接携带真实 <img>：加载时机最早、原生网络行为、可被 FPC 缓存。
 *
 * 为什么要接管（实测线上首页）：
 * - PageBuilder 给每个 slide 生成 .background-image-XXXX{background-image:url(...)}
 *   规则。background-image 不认 loading="lazy"，5 帧全在首屏并发下载（1998KB），
 *   而 <img> 是 position:absolute 铺满 + object-fit:cover，完全盖住该背景——
 *   这层规则在视觉上不起作用，纯网络开销，且使 lazy 失效。
 * - 双 <img> + CSS display 切换不可靠：display:none 与 lazy 的交互是浏览器
 *   启发式行为。改用 <picture> + <source media>，由媒体查询在规范层面决定
 *   下载哪一端，桌面端不再下移动图（实测省 144KB）、移动端不再下桌面图。
 * - 非首帧改 data-src/data-srcset：首屏只下载可见的那一帧，把带宽让给 LCP 图。
 *
 * 顺带接管首页分类 tile 区（.homepage-features-section）：实测该区块在视口外
 * 却于首屏 7 秒内下满 1354KB，占首屏图片流量的 65%——因为它的 <img> 是 CMS 里
 * 手写的裸标签（连 loading 属性都没有），而即便加上 loading="lazy"，Chrome 的
 * lazy 阈值会随网速放大到约 3000px，距视口不足 1000px 的 tile 照样被立刻取用。
 * 所以同样改走 data-src 由加载器提升。不改渲染配置、不改图片文件、不改后台
 * 内容，仅改加载时机。banner 帧本身不走这条路（由 <picture> 接管）。
 *
 * 断点 767px 取自 PageBuilder 自身配置（theme etc/view.xml
 * breakpoints/mobile/conditions/max-width=767px），与官方生成的媒体查询一致。
 *
 * 另挂 WebP：<picture> 已经建好，加一个带 type="image/webp" 的 <source> 是顺理
 * 成章的一步——不支持 WebP 的老浏览器自动回退到原图，不需要任何判断。图取不到
 * 本地文件或转换失败时 forUrl() 返回 null，HTML 与改动前完全一致。
 *
 * 两个入口取到的 URL 都先过 WebpGenerator::sourceUrl()：后台 Insert Image 写进内容
 * 的是 .renditions/<原路径>，那是派生目录且不会按需重建，文件缺失时连原图都会退成
 * 占位灰图——此时退回母图，图片与 webp 副本一起换边，不会留下指向已删文件的引用。
 */
class BannerImgPlugin
{
    /**
     * 移动端媒体查询，须与 PageBuilder generateCssFromImages() 的输出一致
     */
    private const MOBILE_MEDIA = '(max-width: 767px)';

    /**
     * 桌面端媒体查询，与 MOBILE_MEDIA 互补，保证任意视口恰好命中一个 source
     */
    private const DESKTOP_MEDIA = '(min-width: 768px)';

    /**
     * PageBuilder convertBackgroundImages() 生成的类名前缀（uniqid 产物）
     */
    private const BG_CLASS_PREFIX = 'background-image-';

    /**
     * 首页分类 tile 区块的容器类名（CMS 内手写的 raw HTML）
     */
    private const DEFER_SECTION_CLASS = 'homepage-features-section';

    /**
     * 被延迟的裸 <img> 标记类，加载器与 noscript 兜底都靠它定位
     */
    private const DEFER_IMG_CLASS = 'folix-defer';

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var WebpGenerator
     */
    private $webp;

    /**
     * @param LoggerInterface $logger
     * @param WebpGenerator $webp
     */
    public function __construct(LoggerInterface $logger, WebpGenerator $webp)
    {
        $this->logger = $logger;
        $this->webp = $webp;
    }

    /**
     * 渲染 <picture> 并剥离背景图规则后返回
     *
     * @param Template $subject
     * @param string $result
     * @return string
     */
    public function afterFilter(Template $subject, string $result): string
    {
        if ($result === ''
            || (strpos($result, 'data-background-images') === false
                && strpos($result, self::DEFER_SECTION_CLASS) === false)
        ) {
            return $result;
        }

        try {
            return $this->renderPictures($result);
        } catch (\Exception $e) {
            $this->logger->error('Folix_BannerImg: ' . $e->getMessage(), ['exception' => $e]);
            return $result;
        }
    }

    /**
     * DOM 层转换：插入 <picture>，并摘除该节点的背景图类与对应 <style> 规则
     *
     * @param string $html
     * @return string
     */
    private function renderPictures(string $html): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        libxml_use_internal_errors(true);
        $converted = mb_encode_numericentity(
            $html,
            [0x80, 0x10FFFF, 0, 0x1FFFFF],
            'UTF-8'
        );
        $document->loadHTML(
            '<html><body>' . $converted . '</body></html>',
            LIBXML_SCHEMA_CREATE
        );
        libxml_clear_errors();

        $xpath = new DOMXPath($document);
        $nodes = $xpath->query('//*[@data-background-images and normalize-space(@data-background-images) != "{}"]');

        $bgClasses = [];
        $fits = $this->collectFitStyles($document);
        $isFirstSlide = true;
        foreach ($nodes as $node) {
            /* @var DOMElement $node */
            $images = $this->decodeImages($node->getAttribute('data-background-images'));
            if (empty($images['desktop_image']) && empty($images['mobile_image'])) {
                continue;
            }
            $this->insertPicture(
                $node,
                $images,
                $isFirstSlide,
                $fits[$node->getAttribute('data-pb-style')] ?? []
            );
            // 只有真正渲染出 <img> 才允许摘背景——否则该节点会彻底没有图
            $bgClasses = array_merge($bgClasses, $this->detachBackgroundClasses($node));
            $isFirstSlide = false;
        }

        if ($bgClasses !== []) {
            $this->removeBackgroundRules($document, $bgClasses);
        }

        $this->deferSectionImages($document);

        preg_match('/<body>(.+)<\/body><\/html>$/si', $document->saveHTML(), $matches);
        return !empty($matches) ? $matches[1] : $html;
    }

    /**
     * 解析 data-background-images JSON（PageBuilder 存储值可能带反斜杠转义）
     *
     * @param string $value
     * @return array
     */
    private function decodeImages(string $value): array
    {
        $images = json_decode(stripslashes($value), true);
        return is_array($images) ? $images : [];
    }

    /**
     * 创建并插入 <picture>（保持 wrapper 内部原有结构不变，仅插到最前）
     *
     * 两端图都存在时用两个带互补 media 的 <source> 承载，<img> 不写 src：
     * 实测（Chrome，同源 iframe 390/1000px）若把桌面图放在 <img src> 当作
     * picture 的兜底候选，预扫描器会为它建立请求条目——冷缓存的移动访问
     * 等于白下整张桌面 Banner（线上 649KB）。两个 source 都带 media 后
     * 不存在兜底候选，不匹配的一端根本不会被请求。
     * 只配了单端图时退回 <img src>（此时不存在选错端的问题）。
     *
     * 首帧：eager + fetchpriority="high"（LCP 图禁用 lazy）。
     * 其余帧：src/srcset 一律写成 data-* 占位，由 banner-skeleton.phtml 的内联
     *       加载器在首帧落地后错峰提升，首屏只为可见帧付带宽。
     *
     * @param DOMElement $wrapper
     * @param array $images
     * @param bool $isFirstSlide
     * @param array $fit 后台 Background Size / Position 映射出的 object-* 值
     * @return void
     */
    private function insertPicture(DOMElement $wrapper, array $images, bool $isFirstSlide, array $fit = []): void
    {
        $desktop = isset($images['desktop_image']) ? (string) $images['desktop_image'] : '';
        $mobile = isset($images['mobile_image']) ? (string) $images['mobile_image'] : '';
        if ($desktop === '' && $mobile === '') {
            return;
        }
        // 后台选图走 Insert Image，写进内容的可能是 .renditions 派生地址；
        // 那个目录被清掉后连原图都是占位灰图，所以先按磁盘实际情况校正回母图
        $desktop = $this->webp->sourceUrl($desktop);
        $mobile = $this->webp->sourceUrl($mobile);

        $document = $wrapper->ownerDocument;
        $picture = $document->createElement('picture');
        $picture->setAttribute('class', 'folix-banner-picture');

        $bothEnds = $desktop !== '' && $mobile !== '';
        if ($bothEnds) {
            $ends = [[self::MOBILE_MEDIA, $mobile], [self::DESKTOP_MEDIA, $desktop]];
            // WebP 版必须排在同 media 的原图之前：<picture> 取的是第一个 media 命中
            // 且 type 受支持的 source，排在后面就永远不会被选中。
            foreach ($ends as $end) {
                $webp = $this->webp->forUrl($end[1]);
                if ($webp !== null) {
                    $picture->appendChild($this->createSource($document, $end[0], $webp, $isFirstSlide, true));
                }
            }
            foreach ($ends as $end) {
                $picture->appendChild($this->createSource($document, $end[0], $end[1], $isFirstSlide));
            }
            $fallback = '';
        } else {
            $fallback = $desktop !== '' ? $desktop : $mobile;
            // 单端图：不带 media 的 WebP source 命中所有视口，<img> 作无 WebP 回退
            $webp = $this->webp->forUrl($fallback);
            if ($webp !== null) {
                $picture->appendChild($this->createSource($document, '', $webp, $isFirstSlide, true));
            }
        }

        $img = $document->createElement('img');
        $img->setAttribute('class', 'folix-banner-img');
        $img->setAttribute('decoding', 'async');
        $img->setAttribute('alt', '');
        if ($fallback !== '') {
            if ($isFirstSlide) {
                $img->setAttribute('src', $fallback);
            } else {
                // 故意不写 src：无 src 的 <img> 不发起请求，也不渲染破图图标
                $img->setAttribute('data-src', $fallback);
            }
        }
        if ($isFirstSlide) {
            $img->setAttribute('fetchpriority', 'high');
        }
        // 后台的 Background Size / Background Position 写进内联 style：内联优先于
        // _module.less 与 critical CSS 里的 object-fit:cover，那个只是未设样式时的
        // 默认值。客户在后台改这两个字段（或改 Minimum Height）不需要动代码。
        $style = [];
        if (!empty($fit['object-fit'])) {
            $style[] = 'object-fit:' . $fit['object-fit'];
        }
        if (!empty($fit['object-position'])) {
            $style[] = 'object-position:' . $fit['object-position'];
        }
        if ($style !== []) {
            $img->setAttribute('style', implode(';', $style));
        }
        // 非 cover 时图不会铺满盒子，露出的那一条会变成永久骨架扫光，所以去掉骨架
        // ——原生 PageBuilder 的 contain 同样是露出页面底色，行为保持一致
        if (($fit['object-fit'] ?? 'cover') !== 'cover') {
            $img->setAttribute('class', 'folix-banner-img folix-banner-fit-' . $fit['object-fit']);
        }
        $picture->appendChild($img);

        $wrapper->insertBefore($picture, $wrapper->firstChild);
    }

    /**
     * 创建一个带 media 的 <source>
     *
     * fetchpriority 也写进 <source>：规范上 source 同样有该属性，且候选来自
     * srcset 时部分浏览器只看 source 上的值。
     *
     * @param DOMDocument $document
     * @param string $media 空串表示不写 media 属性（对所有视口生效）
     * @param string $url
     * @param bool $eager
     * @param bool $isWebp
     * @return DOMElement
     */
    private function createSource(
        DOMDocument $document,
        string $media,
        string $url,
        bool $eager,
        bool $isWebp = false
    ): DOMElement {
        $source = $document->createElement('source');
        if ($media !== '') {
            $source->setAttribute('media', $media);
        }
        if ($isWebp) {
            $source->setAttribute('type', 'image/webp');
        }
        // 非首帧连同 source 一起延迟，否则 srcset 会绕过 img 的占位直接发起请求
        $source->setAttribute($eager ? 'srcset' : 'data-srcset', $url);
        if ($eager) {
            $source->setAttribute('fetchpriority', 'high');
        }
        return $source;
    }

    /**
     * 从 PageBuilder 的 [data-pb-style=XXXX] 规则里取出 Background Size / Position，
     * 映射成 <img> 的 object-fit / object-position
     *
     * 这两个字段就是后台 slide 样式里的 Cover / Contain / Auto 与下拉框的位置选择，
     * 接管渲染后必须跟着它们走，否则等于把后台设置写死（实测线上第 2 帧选的是
     * contain + left top，而模块此前一律按 cover 输出）。background-repeat 在
     * object-fit 语义里没有对应物，忽略。
     *
     * PB 把 master 与按设备的样式都写在同一张样式表里，后出现的覆盖先出现的，
     * 与浏览器自身的层叠结果一致。
     *
     * @param DOMDocument $document
     * @return array<string, array<string, string>> pb-style ID => style 片段
     */
    private function collectFitStyles(DOMDocument $document): array
    {
        // PB: Cover / Contain / Auto -> CSS background-size: cover / contain / auto
        $sizes = ['cover' => 'cover', 'contain' => 'contain', 'auto' => 'none'];
        $map = [];

        foreach ($document->getElementsByTagName('style') as $style) {
            $css = $style->textContent;
            if (strpos($css, 'data-pb-style=') === false
                || (strpos($css, 'background-size') === false && strpos($css, 'background-position') === false)
            ) {
                continue;
            }
            if (!preg_match_all('/\[data-pb-style=([A-Za-z0-9]+)\]\s*\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($rules as $rule) {
                $entry = [];
                if (preg_match('/background-size\s*:\s*([^;}]+)/', $rule[2], $m)) {
                    $value = strtolower(trim($m[1]));
                    if (isset($sizes[$value])) {
                        $entry['object-fit'] = $sizes[$value];
                    }
                }
                if (preg_match('/background-position\s*:\s*([^;}]+)/', $rule[2], $m)) {
                    $value = trim($m[1]);
                    // 值来自后台生成的 CSS，限死字符集再写进 style 属性
                    if ($value !== '' && preg_match('/^[a-z0-9%.,()\/ -]+$/i', $value)) {
                        $entry['object-position'] = $value;
                    }
                }
                if ($entry !== []) {
                    $map[$rule[1]] = $entry;
                }
            }
        }

        return $map;
    }

    /**
     * 把 tile 区块内的裸 <img> 改为 data-src 占位，并附 noscript 兜底
     *
     * 必须在 PHP 侧做：HTML 一到（CF 边缘缓存约 0.7s）预扫描器就会为 tile 建立
     * 请求，等 JS 跑起来再把 src 挪走已经太晚。只能让它在 HTML 里就没有 src。
     *
     * 仅处理带 http(s) 的普通图片，不碰内联 data: URI 与已处理过的节点，
     * 因此重复执行（同一块被多个 filter 链经过）不会叠加。
     *
     * @param DOMDocument $document
     * @return void
     */
    private function deferSectionImages(DOMDocument $document): void
    {
        $xpath = new DOMXPath($document);
        // 排除自己人的图：banner 图由 <picture> 接管、已带自己的骨架，两边都命中会叠两层扫光。
        // 必须按类名判，不能用 ancestor::*[@data-background-images]：特色区的 row 本身
        // 也带该属性（背景为空、不会渲染 picture），按祖先判会把整个 tile 区一起排除掉。
        // 同样排除 noscript：那是本方法自己补的兜底图，再处理一次就会嵌套 noscript。
        $query = '//*[contains(concat(" ", normalize-space(@class), " "), " '
            . self::DEFER_SECTION_CLASS . ' ")]'
            . '//img[@src and not(@data-src) and not(ancestor::noscript)'
            . ' and not(contains(concat(" ", normalize-space(@class), " "), " folix-banner-img "))]';
        $nodes = $xpath->query($query);
        if (!$nodes || $nodes->length === 0) {
            return;
        }

        foreach (iterator_to_array($nodes) as $img) {
            /* @var DOMElement $img */
            $src = $img->getAttribute('src');
            if (strpos($src, 'http') !== 0 && strpos($src, '/') !== 0) {
                // data:/blob:/协议相对等一律不动，避免把占位图弄成空白
                continue;
            }
            // CMS 里写死的可能是 .renditions 派生地址，而该目录不会按需重建。
            // 文件已不在时改指母图，让 data-src、noscript 兜底图与 webp 三者
            // 一起换边；派生文件在则原样返回，不改变现有行为
            $src = $this->webp->sourceUrl($src);
            $classes = trim($img->getAttribute('class') . ' ' . self::DEFER_IMG_CLASS);
            $img->setAttribute('class', $classes);
            $img->setAttribute('decoding', 'async');
            $img->setAttribute('data-src', $src);
            $img->removeAttribute('src');

            // 包进 <picture> 才能挂 WebP <source>，<img> 继续拿原格式作回退。
            // <picture> 默认 display:contents 不产生盒子，现有的后代选择器
            // img.folix-defer[data-src] 与加载器的 querySelectorAll 都不受影响。
            // WebP source 同样写 data-srcset：直接写 srcset 会让 tile 在首屏就发起
            // 请求，把刚建立起来的延迟加载又破掉。
            $picture = $document->createElement('picture');
            $img->parentNode->insertBefore($picture, $img);
            $picture->appendChild($img);
            $webp = $this->webp->forUrl($src);
            if ($webp !== null) {
                $picture->insertBefore($this->createSource($document, '', $webp, false, true), $img);
            }

            // 无 JS（或内联脚本被拦）时不能永久空着：主题给 tile 预留了
            // aspect-ratio 占位，所以直接补一张真图会让空占位与真图叠成两个方块，
            // noscript 里同时附一条隐藏规则。脚本启用时 noscript 内容是 raw text，
            // 该 <style> 不会被应用。
            // 必须插在 <picture> 外面：picture 只允许 source 与单个 img 作子节点。
            // 兜底图用原格式，不用 WebP——会走到 noscript 的本就是老环境。
            $picture->parentNode->insertBefore(
                $this->createNoscriptFallback($document, $src, $img->getAttribute('alt')),
                $picture->nextSibling
            );
        }
    }

    /**
     * 生成 <noscript><style>隐藏占位</style><img 真图></noscript>
     *
     * 子节点必须用 createElement/appendChild 构造，不能用 innerHTML 那样的字符串
     * 注入（DOMDocument 没有 setInnerHTML，写 nodeValue 会被转义成文本）。
     *
     * @param DOMDocument $document
     * @param string $url
     * @param string $alt
     * @return DOMElement
     */
    private function createNoscriptFallback(DOMDocument $document, string $url, string $alt): DOMElement
    {
        $noscript = $document->createElement('noscript');
        $style = $document->createElement('style');
        $style->appendChild(
            $document->createTextNode('.' . self::DEFER_IMG_CLASS . '[data-src]{display:none}')
        );
        $noscript->appendChild($style);

        $img = $document->createElement('img');
        $img->setAttribute('src', $url);
        $img->setAttribute('alt', $alt);
        $img->setAttribute('decoding', 'async');
        $img->setAttribute('loading', 'lazy');
        $noscript->appendChild($img);

        return $noscript;
    }

    /**
     * 从节点 class 中摘掉 background-image-XXXX，返回摘掉的类名列表
     *
     * @param DOMElement $node
     * @return string[]
     */
    private function detachBackgroundClasses(DOMElement $node): array
    {
        $found = [];
        $kept = [];
        foreach (preg_split('/\s+/', trim($node->getAttribute('class'))) as $class) {
            if ($class === '') {
                continue;
            }
            if (strpos($class, self::BG_CLASS_PREFIX) === 0) {
                $found[] = $class;
                continue;
            }
            $kept[] = $class;
        }
        if ($found !== []) {
            $node->setAttribute('class', implode(' ', $kept));
        }
        return $found;
    }

    /**
     * 清掉 <style> 里针对这些类名的规则块
     *
     * 只删选择器正好是该类名的整块声明，不整块删 <style>：convertBackgroundImages
     * 生成的确实是独立节点，但按类名精确删除可保证万一将来它并入其它样式表时
     * 不会误伤无关规则。删空后节点已无声明才移除元素。
     *
     * @param DOMDocument $document
     * @param string[] $classes
     * @return void
     */
    private function removeBackgroundRules(DOMDocument $document, array $classes): void
    {
        $patterns = [];
        foreach ($classes as $class) {
            $patterns[] = '/\.' . preg_quote($class, '/') . '\s*\{[^{}]*\}/';
        }

        // 快照后再改，避免边遍历边移除
        $styles = iterator_to_array($document->getElementsByTagName('style'));
        foreach ($styles as $style) {
            /* @var DOMElement $style */
            $css = $style->textContent;
            if (strpos($css, 'background-image') === false) {
                continue;
            }
            $stripped = preg_replace($patterns, '', $css);
            // 摘掉内层规则后 PageBuilder 的 @media 外壳会变成空块，一并清掉
            $stripped = preg_replace('/\s*@media[^{}]+\{\s*\}/', '', $stripped);
            if ($stripped === null || $stripped === $css) {
                continue;
            }
            if (strpos($stripped, '{') === false) {
                $style->parentNode->removeChild($style);
            } else {
                $style->nodeValue = $stripped;
            }
        }
    }
}
