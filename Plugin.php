<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Feed.php';
require_once __DIR__ . '/Render.php';

/**
 * 有圈 YouQuan —— 把友链的 RSS 聚合成一个「博友圈」页面。
 *
 * 独立页面免短代码渲染并自带导航图标，后台可管理圈友与文章，支持从 FriendLinks 一键导入。
 * 兼容 Typecho 1.1 / 1.2 / 1.3。
 *
 * @package 有圈
 * @author xiguacaizimi
 * @author_email xiguacaizimi@163.com
 * @link https://www.xiguacaizimi.top
 * @version 1.3.3
 * @since 1.2.0
 */
class YouQuan_Plugin implements Typecho_Plugin_Interface
{
    const VERSION = '1.3.3';

    /** @var int 正在由本插件接管渲染的页面 cid（0 表示未接管） */
    private static $ownPageCid = 0;

    /** @var bool 钩子是否已注册，避免重复注册 */
    private static $booted = false;

    /**
     * 本次请求已渲染过博友圈正文的归档（spl_object_id => true）。
     *
     * 防止过滤器链里同一个回调被排两次时把博友圈输出两遍。
     * 按归档对象区分，不会影响同一次请求里的其它页面。
     *
     * @var array
     */
    private static $shortcodeDone = array();

    /** @var bool 本次请求是否已经尝试过页面接管 */
    private static $takeoverTried = false;

    /**
     * 启用插件。
     */
    public static function activate()
    {
        try {
            YouQuan_Feed::install();
        } catch (Exception $e) {
            // 建表失败不让启用流程中断（例如账号没有 DDL 权限），进面板可以重试
        } catch (Throwable $e) {
            // PHP 7+ 的非 Exception 错误同理
        }
        // 给 Typecho 的设置页留一份同键名的配置行（否则打开设置页会 500）
        YouQuan_Config::syncTypechoRow();

        // 直接建好承载页面（带导航图标），装完就能用，不需要先写短代码
        try {
            YouQuan_Feed::ensurePage();
        } catch (Exception $e) {
            // 建页失败不影响后台使用，可在面板里重试
        }

        // 后台入口：控制台 → 有圈
        //（1.3 起 panelTable 也改成 JSON，Helper 内部已处理；这里再包一层防止面板注册失败影响启用）
        self::ensurePanel();

        return _t('有圈已启用，页面与导航图标已自动创建，请进入「控制台 → 有圈」添加圈友或从友链一键导入。');
    }

    /**
     * 停用插件（保留数据）。
     */
    public static function deactivate()
    {
        self::removePanelEntry();
        return _t('有圈已停用，订阅与文章数据均已保留。');
    }

    /**
     * 插件设置页。
     *
     * 这里放最常改的几项，保存后写入 youquan_options（与后台面板共用同一份数据）。
     */
    public static function config(Typecho_Widget_Helper_Form $form)
    {
        $kv = YouQuan_Config::all();
        $options = Helper::options();
        $panelUrl = Typecho_Common::url('extending.php?panel=YouQuan%2FManage.php', $options->adminUrl);
        $frontUrl = self::shortLink();

        $stats = array('feeds' => 0, 'posts' => 0);
        try {
            $stats['feeds'] = count(YouQuan_Feed::getActiveFeeds());
            $stats['posts'] = YouQuan_Feed::countPosts(array('hidden' => 0));
        } catch (Exception $e) {
            // 数据表还没建好时忽略
        }

        $intro = '<a href="' . htmlspecialchars($panelUrl, ENT_QUOTES, 'UTF-8') . '">进入有圈管理面板</a>'
            . ' &nbsp;·&nbsp; <a href="' . htmlspecialchars($frontUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">查看前台</a>'
            . ' &nbsp;·&nbsp; 当前 <strong>' . (int) $stats['feeds'] . '</strong> 位圈友，'
            . '<strong>' . (int) $stats['posts'] . '</strong> 篇文章。'
            . '圈友与文章的增删、导入、抓取都在管理面板里。';

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'title',
            null,
            $kv['title'],
            _t('页面大标题'),
            $intro
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'subtitle',
            null,
            $kv['subtitle'],
            _t('标题下的说明文字'),
            _t('留空则不显示。例如「圈友们的最近更新」。')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'page_slug',
            null,
            $kv['page_slug'],
            _t('短链接别名'),
            _t('访问 /%s 会跳到有圈页面。只允许字母、数字、下划线和连字符。', $kv['page_slug'])
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'layout',
            array('list' => _t('列表流'), 'grid' => _t('卡片流')),
            $kv['layout'] === 'grid' ? 'grid' : 'list',
            _t('前台布局'),
            _t('列表流与主题文章列表一致；卡片流适合圈友较多时浏览。')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'per_page',
            null,
            (string) $kv['per_page'],
            _t('每页文章数'),
            _t('建议 8 – 20。')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Select(
            'auto_refresh',
            array('1' => _t('开启'), '0' => _t('关闭')),
            $kv['auto_refresh'] ? '1' : '0',
            _t('自动刷新'),
            _t('访客打开有圈时，在响应结束后顺带抓取过期订阅，不拖慢页面。')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'refresh_interval',
            null,
            (string) $kv['refresh_interval'],
            _t('刷新间隔（分钟）'),
            _t('只对开启自动刷新的源生效。')
        ));

        $form->addInput(new Typecho_Widget_Helper_Form_Element_Text(
            'keep_per_feed',
            null,
            (string) $kv['keep_per_feed'],
            _t('每个圈友保留条数'),
            _t('超出后自动裁剪更早的文章，用来控制数据库体积。')
        ));
    }

    /**
     * 保存插件设置：写入独立的 youquan_options 表。
     *
     * 定义了 configHandle 后 Typecho 不再把设置序列化进 options.plugins，
     * 后台面板与这里改的是同一份数据，不会出现两处不一致。
     *
     * @param array $settings
     * @param bool $isInit
     * @return void
     */
    public static function configHandle(array $settings, $isInit = false)
    {
        $keys = array('title', 'subtitle', 'page_slug', 'per_page', 'layout', 'auto_refresh', 'refresh_interval', 'keep_per_feed');
        $pairs = array();

        foreach ($keys as $key) {
            if (!array_key_exists($key, $settings)) continue;
            $value = $settings[$key];

            if (in_array($key, array('per_page', 'refresh_interval', 'keep_per_feed'), true)) {
                $value = (int) $value;
                if ($value < 1) continue;
                if ($key === 'per_page' && $value > 50) $value = 50;
                if ($key === 'refresh_interval' && $value < 5) $value = 5;
                if ($key === 'keep_per_feed' && $value > 200) $value = 200;
            }

            if ($key === 'layout') {
                $value = $value === 'grid' ? 'grid' : 'list';
            }
            if ($key === 'auto_refresh') {
                $value = ($value === '1' || $value === 1 || $value === true) ? 1 : 0;
            }
            if ($key === 'page_slug') {
                $value = YouQuan_Feed::sanitizeSlug($value);
                if ($value === '') continue;
            }

            $pairs[$key] = $value;
        }

        if ($pairs) {
            YouQuan_Config::setMany($pairs);
        }

        // 让 Typecho 设置页下次打开时读到的是最新值
        YouQuan_Config::syncTypechoRow();
    }

    public static function personalConfig(Typecho_Widget_Helper_Form $form)
    {
    }

    /**
     * 注册运行期钩子。
     *
     * 放在插件文件加载阶段注册，这样直接覆盖升级插件文件也能立即生效，
     * 不需要重新停用/启用。
     */
    public static function boot()
    {
        if (self::$booted) return;
        self::$booted = true;

        // 短代码：没有走接管渲染时（非 ilogs 主题）依然可以用 [youquan] 嵌入
        Typecho_Plugin::factory('Widget_Abstract_Contents')->contentEx = array('YouQuan_Plugin', 'parseContent');

        // 独立页面接管：有圈页面不写短代码也能直接显示（对齐图库插件的做法）
        //
        // 这里只写一种写法：Typecho 1.2+ 内部会把类名归一化（反斜杠转下划线），
        // 'Widget\Archive' 与 'Widget_Archive' 归一化后是同一个 handle。
        // 两处都写会让同一个回调注册两次 —— beforeRender 白跑一遍，
        // activated 记录里也会多出一份，停用时被按内容比对整份摘掉。
        // 只写下划线形式，1.1（无归一化）与 1.2 / 1.3 都能匹配。
        Typecho_Plugin::factory('Widget_Archive')->beforeRender = array('YouQuan_Plugin', 'beforeRender');

        // 短链接：/youquan → 有圈页面
        Typecho_Plugin::factory('index.php')->begin = array('YouQuan_Plugin', 'route');
    }

    /**
     * 检查后台菜单里是否还有「有圈」这个面板。
     *
     * 两个坑：
     * 1. Typecho 的后台菜单规则是 parent[K] 对应 child[10 + K]，
     *    只调 addPanel() 而不调 addMenu() 的话，面板挂错了位置，菜单里根本不会出现；
     * 2. 有别的插件（尤其是老版本的图库插件）会用 unserialize() 读 panelTable，
     *    在 Typecho 1.3 上读出 false 后把整张菜单表覆盖成只剩自己一项，
     *    于是「有圈」的菜单入口被删掉，后台面板就进不去了。
     *
     * @return bool
     */
    public static function panelRegistered()
    {
        $table = YouQuan_Config::readOptionArray('panelTable');
        $url = 'extending.php?panel=' . urlencode('YouQuan/Manage.php');

        $menus = isset($table['parent']) && is_array($table['parent']) ? $table['parent'] : array();
        $children = isset($table['child']) && is_array($table['child']) ? $table['child'] : array();
        $files = isset($table['file']) && is_array($table['file']) ? $table['file'] : array();

        $file = urlencode('YouQuan/Manage.php');
        if (!in_array($file, $files, true)) return false;

        foreach ($menus as $key => $name) {
            if ((string) $name !== '有圈') continue;

            $childKey = 10 + $key;
            if (!isset($children[$childKey])) return false;

            foreach ((array) $children[$childKey] as $item) {
                if (isset($item[2]) && $item[2] === $url) return true;
            }
        }

        return false;
    }

    /**
     * 补回后台菜单入口（幂等）。
     *
     * addMenu() / addPanel() 在 Typecho 1.2 与 1.3 上签名一致，
     * 存储格式的差异由它们内部自己处理，这里不用操心。
     *
     * @return bool
     */
    public static function ensurePanel()
    {
        if (self::panelRegistered()) return true;

        try {
            $table = YouQuan_Config::readOptionArray('panelTable');
            $menus = isset($table['parent']) && is_array($table['parent']) ? $table['parent'] : array();

            $parentKey = null;
            foreach ($menus as $key => $name) {
                if ((string) $name === '有圈') { $parentKey = $key; break; }
            }

            if ($parentKey === null) {
                // addMenu() 返回「父菜单下标 + 10」，正好是 addPanel() 要用的子菜单下标
                $index = Helper::addMenu(_t('有圈'));
            } else {
                $index = 10 + $parentKey;
            }

            Helper::addPanel($index, 'YouQuan/Manage.php', _t('有圈'), _t('管理博友圈订阅与文章'), 'administrator');

            return true;
        } catch (Exception $e) {
            return false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * 移除后台菜单入口（停用插件时调用）。
     * @return void
     */
    public static function removePanelEntry()
    {
        try {
            $table = YouQuan_Config::readOptionArray('panelTable');
            $file = urlencode('YouQuan/Manage.php');
            $url = 'extending.php?panel=' . $file;

            $menus = isset($table['parent']) && is_array($table['parent']) ? $table['parent'] : array();
            $children = isset($table['child']) && is_array($table['child']) ? $table['child'] : array();
            $files = isset($table['file']) && is_array($table['file']) ? $table['file'] : array();

            foreach ($menus as $key => $name) {
                if ((string) $name !== '有圈') continue;

                $childKey = 10 + $key;
                if (isset($children[$childKey])) {
                    foreach ((array) $children[$childKey] as $i => $item) {
                        if (isset($item[2]) && $item[2] === $url) unset($children[$childKey][$i]);
                    }
                    if (!$children[$childKey]) unset($children[$childKey]);
                }

                // 这个父菜单下再没有别的子项了，父菜单也一并去掉
                if (!isset($children[$childKey])) unset($menus[$key]);
            }

            $pos = array_search($file, $files, true);
            if ($pos !== false) unset($files[$pos]);

            $table['parent'] = $menus;
            $table['child'] = $children;
            $table['file'] = array_values($files);

            YouQuan_Config::writeOptionArray('panelTable', $table);
        } catch (Exception $e) {
            // 停用流程不因菜单清理失败而中断
        } catch (Throwable $e) {
        }
    }

    /**
     * 环境自检：把影响前台显示的几项状态一次性列出来。
     *
     * @return array
     */
    public static function diagnostics()
    {
        $items = array();

        $version = '';
        if (class_exists('\Typecho\Common') && defined('\Typecho\Common::VERSION')) {
            $version = (string) constant('\Typecho\Common::VERSION');
        }
        $items[] = array('Typecho 版本', $version !== '' ? $version : '未知', $version !== '');

        $hooks = self::hooksRegistered();
        $items[] = array('插件钩子', $hooks ? '已注册' : '未注册（前台不会接管页面）', $hooks);

        $panel = self::panelRegistered();
        $items[] = array('后台菜单', $panel ? '正常' : '缺失（用下面的按钮补回）', $panel);

        $page = self::resolvePage();
        $items[] = array('承载页面', $page ? $page['title'] . '（/'.$page['slug'].'）' : '未绑定', (bool) $page);

        $fields = $page ? YouQuan_Feed::pageFields((int) $page['cid']) : array();
        $hasIcon = !empty($fields['iconPage']);
        $items[] = array('导航图标', $hasIcon ? '已写入' : '缺失', $hasIcon);

        $css = is_file(__DIR__ . '/assets/front.css');
        $items[] = array('前台样式文件', $css ? '正常' : '缺失（front.css 未上传）', $css);

        return $items;
    }

    /**
     * 检查钩子是否已经写进 options.plugins。
     *
     * Typecho 的插件钩子只在「启用那一刻」持久化，运行时并不会加载插件文件；
     * 所以如果升级文件后没有重新启用，新钩子就不会生效 —— 这里用来诊断。
     *
     * @return bool
     */
    public static function hooksRegistered()
    {
        // 必须查数据库，不能只看内存：
        // 插件文件被加载时 boot() 会把钩子注册进内存，只看内存会一直误判成「已注册」，
        // 于是数据库里其实早就丢了钩子也检测不出来。
        $plugins = YouQuan_Config::readOptionArray('plugins');
        if (empty($plugins['handles']) || !is_array($plugins['handles'])) return false;

        $need = array(
            'Widget_Archive:beforeRender' => array('YouQuan_Plugin', 'beforeRender'),
            'Widget_Abstract_Contents:contentEx' => array('YouQuan_Plugin', 'parseContent'),
            'index.php:begin' => array('YouQuan_Plugin', 'route'),
        );
        foreach ($need as $key => $callback) {
            if (empty($plugins['handles'][$key]) || !is_array($plugins['handles'][$key])) return false;

            // 不能只判断组件非空：FileInsert 等插件也使用 beforeRender/contentEx。
            // 必须确认其中有圈自己的回调确实还在。
            if (!in_array($callback, $plugins['handles'][$key], true)) return false;
        }

        return true;
    }

    /**
     * 重新把钩子写入 options.plugins（不动数据、不需要停用再启用）。
     *
     * 用于「升级插件文件后钩子没生效」的情况：Typecho 只在启用时记录钩子，
     * 覆盖升级不会自动补上新增的 beforeRender。
     *
     * @return bool
     */
    public static function reregisterHooks()
    {
        try {
            // 插件文件已被加载过（调用本方法即意味着已加载），钩子此时已注册在内存里
            self::boot();

            if (!method_exists('Typecho_Plugin', 'export')) return false;

            // 基底必须用数据库里的值：内存里的 export() 未必完整
            // （有些上下文根本没跑过 Plugin::init()），直接拿它写回会抹掉
            // 其它插件的启用记录，让它们变成「未启用」。
            $export = YouQuan_Config::readOptionArray('plugins');
            if (!is_array($export) || !$export) {
                $export = Typecho_Plugin::export();
            }
            if (!isset($export['handles']) || !is_array($export['handles'])) $export['handles'] = array();
            if (!isset($export['activated']) || !is_array($export['activated'])) $export['activated'] = array();

            // 精确写出本插件的三个钩子，不把别的插件的临时句柄带进来
            $ours = array(
                'Widget_Archive:beforeRender' => array(array('YouQuan_Plugin', 'beforeRender')),
                'Widget_Abstract_Contents:contentEx' => array(array('YouQuan_Plugin', 'parseContent')),
                'index.php:begin' => array(array('YouQuan_Plugin', 'route')),
            );

            foreach ($ours as $component => $callbacks) {
                $existing = isset($export['handles'][$component]) && is_array($export['handles'][$component])
                    ? $export['handles'][$component] : array();
                $callback = $callbacks[0];

                // 先移除有圈的重复回调，再追加一份。绝不能固定写「0」：
                // 那个位置很可能已经是 FileInsert 或其它插件的回调。
                $kept = array();
                foreach ($existing as $key => $item) {
                    if (is_array($item) && $item === $callback) continue;
                    $kept[$key] = $item;
                }
                $kept[] = $callback;
                $export['handles'][$component] = $kept;
            }

            $export['activated']['YouQuan'] = array('handles' => $ours);

            // 清理「连坐」：Typecho 的 activated 记录来自启用那一刻的临时句柄快照，
            // 若那次请求里也加载了本插件的文件，我们的回调会被记到别的插件名下；
            // 之后那个插件被停用时，会按回调内容把我们的钩子一起摘掉，
            // 结果就是「插件显示已启用，前台却完全没反应」。
            // 这里把不属于它们的回调从记录里剔除，根除这条隐患。
            foreach ($export['activated'] as $name => $act) {
                if ($name === 'YouQuan') continue;
                if (!isset($act['handles']) || !is_array($act['handles'])) continue;

                foreach ($act['handles'] as $component => $callbacks) {
                    if (!is_array($callbacks)) continue;

                    // 只剔除属于我们的那几项，别人的回调必须原样保留
                    $kept = array();
                    foreach ($callbacks as $cb) {
                        if (is_array($cb) && isset($cb[0]) && $cb[0] === 'YouQuan_Plugin') continue;
                        $kept[] = $cb;
                    }

                    if (count($kept) === count($callbacks)) continue;

                    if ($kept) {
                        $export['activated'][$name]['handles'][$component] = $kept;
                    } else {
                        unset($export['activated'][$name]['handles'][$component]);
                    }
                }
            }

            $db = Typecho_Db::get();
            $name = 'plugins';
            $row = $db->fetchRow($db->select('value')->from('table.options')->where('name = ?', $name));

            $encoding = YouQuan_Config::optionsEncoding();
            if ($row) {
                $stored = trim((string) $row['value']);
                if ($stored !== '' && ($stored[0] === '{' || $stored[0] === '[')) $encoding = 'json';
            }

            $value = YouQuan_Config::encodeOptions($export, $encoding);
            if ($row) {
                $db->query($db->update('table.options')->rows(array('value' => $value))->where('name = ?', $name));
            } else {
                $db->query($db->insert('table.options')->rows(array('name' => $name, 'user' => 0, 'value' => $value)));
            }

            return true;
        } catch (Exception $e) {
            return false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * 自动自愈：钩子或后台菜单缺失时自动修好。
     *
     * 后台打开「有圈」面板时调用一次 —— 用户不必记得手动点「修复钩子」。
     * 已经在正常状态时不会写库。
     *
     * @return bool 是否发生了修复
     */
    public static function autoRepair()
    {
        $needHooks = !self::hooksRegistered();
        $needPanel = !self::panelRegistered();
        if (!$needHooks && !$needPanel) return false;

        $fixed = false;

        if ($needHooks) {
            if (self::reregisterHooks()) $fixed = true;
        }

        if ($needPanel) {
            if (self::ensurePanel()) $fixed = true;
        }

        return $fixed;
    }

    /**
     * 独立页面渲染接管。
     *
     * 命中有圈页面时用主题自己的页头 / 左栏 / 导航 / 页脚包一层，
     * 中间输出博友圈，然后 exit —— 这样页面上既不用写短代码，
     * 也不会出现主题的空正文区域。
     *
     * @param mixed $archive
     * @return void
     */
    public static function beforeRender($archive)
    {
        if (!is_object($archive)) return;

        if (self::$takeoverTried) return;
        self::$takeoverTried = true;

        if (!self::isPageArchive($archive)) return;

        $page = self::resolvePage();
        if (!$page) return;

        // 1.3 给核心类加了类型声明，未初始化的类型化属性直接读取会抛 Error，
        // 用 isset() 判断既安全又不会触发 "accessed before initialization"。
        if (!isset($archive->cid)) return;
        if ((int) $archive->cid !== (int) $page['cid']) return;

        // 有圈是带查询参数的动态页面，禁止 CDN 把不同页码/筛选缓存成同一份 HTML。
        self::preventCache();

        // 标记「这一页由本插件自己输出」。主题的 header.php / 摘要函数往往会在
        // 我们输出正文之前先读一次 $this->content，若不加这个标记就会触发
        // contentEx 再渲染一遍：既白白渲染一次，也会让 CSS 文本被当成摘要塞进
        // <meta name="description">，同时把样式标记用掉导致正文没有样式。
        self::$ownPageCid = (int) $page['cid'];

        // 主题不支持这套模板片段时返回 false，交回主题正常渲染（短代码兜底）
        if (!YouQuan_Render::page($archive)) {
            self::$ownPageCid = 0;
            return;
        }

        exit;
    }

    /* ---------------------------------------------------------------------
     * 短代码
     * ------------------------------------------------------------------ */

    /**
     * 内容过滤器：把 [youquan ...] 替换成博友圈列表。
     *
     * @param string $content
     * @param mixed $archive
     * @return string
     */
    public static function parseContent($content, $archive = null)
    {
        if (!is_string($content) || strpos($content, '[youquan') === false) {
            return $content;
        }

        // 这一页正由 templates/page.php 自己输出正文。
        // 注意：Typecho 的 contentEx 在 Archive::execute() 阶段就会执行（早于 beforeRender），
        // 所以不能只靠 $ownPageCid 判断，必须直接认「这是不是有圈承载页」。
        if (self::isHostArchive($archive)) {
            self::preventCache();
            return '';
        }

        // 短代码嵌入在非接管页面时同样带分页/筛选，不能只给接管页发送缓存头。
        self::preventCache();

        // 同一次请求里 contentEx 可能被调用多次（有的插件会在两个 handle 上注册同一个组件，
        // 归一化后其实是同一个组件，回调就会排两次）。渲染两遍会把博友圈输出两次，
        // 这里按归档的 cid + 类型去重（不能用 spl_object_id，对象销毁后 id 会被复用）。
        $doneKey = 'x';
        if (is_object($archive) && isset($archive->cid)) {
            $doneKey = (int) $archive->cid . ':' . (isset($archive->type) ? (string) $archive->type : '');
        }
        if (isset(self::$shortcodeDone[$doneKey])) return '';
        self::$shortcodeDone[$doneKey] = true;

        // Markdown 会把独占一行的短代码包成 <p><code>[youquan]</code></p>，
        // 先剥掉这层包裹，避免卡片被塞进 code/p 里导致排版错乱。
        $pattern = '\[youquan\b[^\]]*\]';
        $content = preg_replace('/<p>\s*<code>\s*(' . $pattern . ')\s*<\/code>\s*<\/p>/i', '$1', $content);
        $content = preg_replace('/<code>\s*(' . $pattern . ')\s*<\/code>/i', '$1', $content);
        $content = preg_replace('/<p>\s*(' . $pattern . ')\s*<\/p>/i', '$1', $content);

        $matched = false;
        $content = preg_replace_callback('/' . $pattern . '/i', function ($match) use (&$matched) {
            $matched = true;
            return YouQuan_Render::feed(self::parseShortcodeArgs($match[0]), false);
        }, $content);

        return $content;
    }

    /**
     * 判断归档是不是「页面」。
     *
     * 不能只看 is('page')：Typecho 的 Archive::is() 比的是 archiveType，
     * 而 archiveType 要到 render 阶段才解析成 'page'，在 execute 阶段仍是 'index'。
     * 所以优先看内容的 type 字段。
     *
     * @param mixed $archive
     * @return bool
     */
    private static function isPageArchive($archive)
    {
        if (!is_object($archive)) return false;

        if (isset($archive->type) && (string) $archive->type === 'page') return true;

        if (method_exists($archive, 'is')) {
            try {
                if ($archive->is('page')) return true;
            } catch (Exception $e) {
                return false;
            } catch (Throwable $e) {
                return false;
            }
        }

        return false;
    }

    /**
     * 判断当前归档是不是「有圈承载页」。
     *
     * @param mixed $archive
     * @return bool
     */
    private static function isHostArchive($archive)
    {
        if (!self::isPageArchive($archive)) return false;

        if (!isset($archive->cid)) return false;
        $cid = (int) $archive->cid;
        if ($cid <= 0) return false;

        $matched = false;

        $bound = (int) YouQuan_Config::int('page_cid', 0);
        if ($bound > 0 && $cid === $bound) {
            $matched = true;
        } else {
            $slug = trim((string) YouQuan_Config::get('page_slug', 'youquan'), '/');
            if ($slug !== '' && isset($archive->slug) && (string) $archive->slug === $slug) {
                $matched = true;
            }
        }

        if (!$matched) return false;

        // 只有确定会接管渲染时才清空正文，主题不支持时保留短代码兜底，页面不会变空
        return YouQuan_Render::themeDirFor($archive) !== '';
    }

    /**
     * 解析短代码属性： [youquan layout="grid" per_page="6" title="博友圈" filter="0" head="1"]
     *
     * @param string $tag
     * @return array
     */
    private static function parseShortcodeArgs($tag)
    {
        $args = array();
        if (preg_match_all('/([a-zA-Z_]+)\s*=\s*["\']([^"\']*)["\']/', $tag, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $item) {
                $args[strtolower($item[1])] = trim($item[2]);
            }
        }

        $map = array(
            'per_page'    => 'per_page',
            'limit'       => 'per_page',
            'layout'      => 'layout',
            'title'       => 'title',
            'filter'      => 'show_filter',
            'head'        => 'show_head',
            'src'         => 'fid',
            'order'       => 'order',
        );

        $result = array();
        foreach ($map as $key => $target) {
            if (!isset($args[$key]) || $args[$key] === '') continue;
            $value = $args[$key];
            if (in_array($target, array('show_filter', 'show_head'), true)) {
                $value = ($value === '0' || strtolower($value) === 'false' || strtolower($value) === 'no') ? false : true;
            } elseif ($target === 'per_page' || $target === 'fid') {
                $value = (int) $value;
            }
            $result[$target] = $value;
        }
        return $result;
    }

    /* ---------------------------------------------------------------------
     * 动态页面缓存
     * ------------------------------------------------------------------ */

    /**
     * 有圈动态响应需要发送的缓存头。
     *
     * 有圈通过 yq_page / yq_src 查询参数翻页和筛选。EdgeOne 会把 .html 默认缓存
     * 两小时，而站点的缓存键可能不带查询参数；若不明确禁止缓存，不同页码会
     * 共用一份 HTML，出现翻页无效、旧文章串页、筛选结果错乱。
     *
     * 这些响应头只在实际输出有圈的请求上发送，不影响其它页面与静态资源。
     *
     * @return array
     */
    public static function cacheHeaders()
    {
        return array(
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0, s-maxage=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'CDN-Cache-Control' => 'no-store',
            'Surrogate-Control' => 'no-store',
        );
    }

    /**
     * 禁止浏览器与 CDN 保存当前有圈动态响应。
     *
     * @return void
     */
    private static function preventCache()
    {
        if (headers_sent()) return;

        foreach (self::cacheHeaders() as $name => $value) {
            header($name . ': ' . $value, true);
        }
    }

    /* ---------------------------------------------------------------------
     * 短链接路由
     * ------------------------------------------------------------------ */

    /**
     * 拦截 /{page_slug} 并把访客送到有圈页面。
     */
    public static function route()
    {
        $slug = trim((string) YouQuan_Config::get('page_slug', 'youquan'), '/');
        if ($slug === '') return;

        $path = self::relativePath();
        if ($path === null) return;
        if (strcasecmp($path, '/' . $slug) !== 0) return;

        // 302 与页面未创建提示也不能被 CDN 缓存，否则创建页面后仍会跳旧地址或显示旧提示。
        self::preventCache();

        $page = self::resolvePage();

        if ($page) {
            self::redirect(self::pageTarget($page));
        }

        // 页面还没建：管理员访问时自动创建，其他访客给出提示
        if (self::isAdmin()) {
            $page = YouQuan_Feed::ensurePage(YouQuan_Config::get('title', '博友圈'), $slug);
            if ($page) {
                self::redirect(self::pageTarget($page));
            }
        }

        self::noticePage();
    }

    /**
     * 解析当前请求相对于站点根的路径（如 /youquan）。
     * @return string|null
     */
    private static function relativePath()
    {
        if (empty($_SERVER['REQUEST_URI'])) return null;

        $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (!$path) return null;
        $path = rawurldecode($path);

        try {
            $options = Helper::options();
            $sitePath = rtrim((string) parse_url($options->siteUrl, PHP_URL_PATH), '/');
        } catch (Exception $e) {
            $sitePath = '';
        }

        if ($sitePath !== '' && stripos($path, $sitePath) === 0) {
            $path = substr($path, strlen($sitePath));
        }
        $path = preg_replace('#^/index\.php#i', '', $path);
        $path = '/' . trim($path, '/');

        return $path;
    }

    /**
     * 取已绑定的页面，未绑定则按 slug 查找。
     * @return array|null
     */
    public static function resolvePage()
    {
        $cid = YouQuan_Config::int('page_cid', 0);
        if ($cid > 0) {
            $page = YouQuan_Feed::getPage($cid);
            if ($page) return $page;
        }

        $slug = trim((string) YouQuan_Config::get('page_slug', 'youquan'), '/');
        if ($slug === '') return null;

        $page = YouQuan_Feed::getPageBySlug($slug);
        if ($page) {
            YouQuan_Config::set('page_cid', (int) $page['cid']);
        }
        return $page ?: null;
    }

    /**
     * 短链接地址（含站点根）。
     * @return string
     */
    public static function shortLink()
    {
        $slug = trim((string) YouQuan_Config::get('page_slug', 'youquan'), '/');
        if ($slug === '') $slug = 'youquan';
        // 站点开了 rewrite 时 /youquan，否则 /index.php/youquan
        if (Helper::options()->rewrite && Helper::options()->rewrite === '1') {
            return Typecho_Common::url($slug, Helper::options()->siteUrl);
        }
        return Typecho_Common::url('index.php/' . $slug, Helper::options()->siteUrl);
    }

    /**
     * 页面地址。
     * @return string
     */
    public static function pageTarget($page)
    {
        $target = YouQuan_Feed::pageUrl($page);
        if (!empty($_SERVER['REQUEST_URI'])) {
            $query = parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY);
            if ($query) {
                $target .= (strpos($target, '?') === false ? '?' : '&') . $query;
            }
        }
        return $target;
    }

    private static function redirect($url)
    {
        if (!headers_sent()) {
            header('Location: ' . $url, true, 302);
        } else {
            echo '<script>location.replace(' . json_encode($url) . ');</script>';
        }
        exit;
    }

    /**
     * 页面不存在时的提示页。
     */
    private static function noticePage()
    {
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8', true, 404);
        }
        $adminUrl = Typecho_Common::url('extending.php?panel=YouQuan%2FManage.php', Helper::options()->adminUrl);
        $siteName = htmlspecialchars(Helper::options()->title, ENT_QUOTES, 'UTF-8');
        $loginUrl = Typecho_Common::url('login.php', Helper::options()->adminUrl);
        $isLogin = self::isAdmin();

        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>博友圈 - ' . $siteName . '</title>'
            . '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'background:#f2f1f6;font-family:"Microsoft JhengHei",-apple-system,"PingFang SC",sans-serif;color:#212529}'
            . '.box{max-width:420px;margin:24px;padding:32px;background:#fff;border-radius:12px;'
            . 'box-shadow:0 6px 24px rgba(31,45,61,.08);text-align:center}'
            . 'h1{font-size:18px;font-weight:600;margin:0 0 10px}p{font-size:13.5px;line-height:1.8;color:#6b7280;margin:0 0 18px}'
            . 'a{display:inline-block;padding:8px 18px;border-radius:8px;background:#0d6efd;color:#fff;'
            . 'font-size:13px;text-decoration:none}a:hover{background:#0b5ed7}</style></head><body><div class="box">'
            . '<h1>博友圈页面还没有创建</h1>'
            . '<p>短链接已经生效，但对应的有圈页面不存在。请到后台「控制台 → 有圈 → 设置」点击「创建有圈页面」。</p>'
            . '<a href="' . htmlspecialchars($isLogin ? $adminUrl : $loginUrl, ENT_QUOTES, 'UTF-8') . '">'
            . ($isLogin ? '前往有圈后台' : '登录后台') . '</a>'
            . '</div></body></html>';
        exit;
    }

    /**
     * 当前访客是否管理员。
     * @return bool
     */
    public static function isAdmin()
    {
        try {
            $user = Typecho_Widget::widget('Widget_User');
            return $user && $user->hasLogin() && $user->pass('administrator', true);
        } catch (Exception $e) {
            return false;
        }
    }
}

// 载入即注册钩子（覆盖升级后无需重新启用插件）
if (class_exists('Typecho_Plugin')) {
    YouQuan_Plugin::boot();
}

/*
 * 主题模板标签：在主题模板里写 youquan() 即可直接输出博友圈，
 * 也可以传参：youquan(array('layout' => 'grid'));
 */
if (!function_exists('youquan')) {
    /**
     * 在主题模板中直接输出博友圈。
     * @param array $args
     * @return void
     */
    function youquan($args = array())
    {
        echo YouQuan_Render::feed($args, false);
    }
}

if (!function_exists('youquan_url')) {
    /**
     * 有圈短链接。
     * @return string
     */
    function youquan_url()
    {
        return YouQuan_Plugin::shortLink();
    }
}
