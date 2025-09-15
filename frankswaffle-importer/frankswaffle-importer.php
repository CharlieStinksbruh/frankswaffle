<?php
/*
Plugin Name: FranksWaffle Blog Importer
Description: Import posts from XML sitemaps or pasted URLs (paging + filters + queued importer). Extracts main content; **hotlinks images** (no uploads) handling lazy/picture/noscript/amp/background; inserts a pastel purple comparison table and a compact top-picks grid; cleans bylines/fact-check/dates; creates categories; sets author to Charlie; Amazon link tools (tag audit, retag-by-tag, link list with Search Amazon UK + replace). Strips bestrevie.ws links. Preserves "Shop Now"/"Check price"/"Check Amazon" buttons with original href.
Version: 2.9.9
Author: FranksWaffle
*/

if (!defined('ABSPATH')) exit;

if (!class_exists('FW_Blog_Importer')):
class FW_Blog_Importer {
    const NONCE = 'fw_importer_nonce';
    const OPTION_SITEMAP = 'fw_sitemap_url';
    const TRANSIENT_LAST_URLS = 'fw_last_sitemap_urls';
    const OPTION_AMZ_TAG = 'fw_amazon_tag';
    const OPTION_TEXT_RULES = 'fw_text_rules';
    const OPTION_LINK_RULES = 'fw_link_rules';
    const META_IMPORTED = '_fw_imported';
    const META_SOURCE = '_fw_source_url';

    public static function activate(){
        if (version_compare(PHP_VERSION, '7.4', '<')) wp_die('FranksWaffle Importer needs PHP 7.4+.');
        if (!function_exists('simplexml_load_string')) wp_die('SimpleXML ext required.');
        if (!class_exists('DOMDocument')) wp_die('DOM ext required.');
        if (!get_option(self::OPTION_AMZ_TAG)) update_option(self::OPTION_AMZ_TAG, 'frankswaffle-21');
        if (!get_option(self::OPTION_TEXT_RULES)) update_option(self::OPTION_TEXT_RULES, [
            ['find'=>'BestReviews', 'replace'=>'FranksWaffle'],
            ['find'=>'Best Review', 'replace'=>'FranksWaffle'],
        ]);
    }

    public function __construct(){
        add_action('admin_menu', [$this,'menus']);
        add_action('admin_post_fw_load_sitemap', [$this,'load_sitemap']);
        add_action('admin_post_fw_add_urls', [$this,'add_manual_urls']);
        add_action('admin_post_fw_import_now', [$this,'import_now']);
        add_action('wp_ajax_fw_import_one', [$this,'ajax_import_one']);
        add_action('admin_post_fw_save_link_rules', [$this,'save_link_rules']);
        add_action('admin_post_fw_run_link_rules', [$this,'run_link_rules']);
        add_action('admin_post_fw_replace_amz', [$this,'replace_amz']);
        add_action('admin_post_fw_retag_by_tag', [$this,'retag_by_tag']);
    }

    public function menus(){
        add_menu_page('FW Importer','FW Importer','manage_options','fw-importer',[$this,'page_import'],'dashicons-rss',60);
        add_submenu_page('fw-importer','Amazon Links','Amazon Links','manage_options','fw-amazon-links',[$this,'page_amazon_links']);
        add_menu_page('Link Tools','Link Tools','manage_options','fw-link-tools',[$this,'page_links'],'dashicons-admin-links',61);
    }

    private function pager_links($current, $pages){
        $current = max(1,(int)$current);
        $pages = max(1,(int)$pages);
        if ($pages<=1) return '';
        $base = remove_query_arg(['fw_page'], $_SERVER['REQUEST_URI']);
        $mk = function($p,$label,$disabled=false,$active=false) use ($base){
            if ($disabled) return '<span class="tablenav-pages-navspan button disabled">'.$label.'</span>';
            if ($active) return '<span class="button button-primary" style="pointer-events:none">'.$label.'</span>';
            return '<a class="button" href="'.esc_url(add_query_arg('fw_page',$p,$base)).'">'.$label.'</a>';
        };
        $html  = '<div class="tablenav-pages" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">';
        $html .= $mk(1,'« First', $current<=1);
        $html .= $mk(max(1,$current-1),'‹ Prev', $current<=1);
        $window=2; $start=max(1,$current-$window); $end=min($pages,$current+$window);
        if ($start>1) $html.='<span class="button disabled">…</span>';
        for($i=$start;$i<=$end;$i++) $html.=$mk($i,(string)$i,false,$i==$current);
        if ($end<$pages) $html.='<span class="button disabled">…</span>';
        $html .= $mk(min($pages,$current+1),'Next ›', $current>=$pages);
        $html .= $mk($pages,'Last »', $current>=$pages);
        $html .= '</div>';
        return $html;
    }

    private function sticky_bar($showing){
        $ajax_nonce = wp_create_nonce(self::NONCE);
        $ajax_url = admin_url('admin-ajax.php');
        ?>
        <div style="position:sticky;top:60px;background:#fff;padding:8px 0;z-index:10;border-bottom:1px solid #ddd;display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
            <button class="button button-primary" id="fw-start-import" type="button">Start Import (queued)</button>
            <button class="button" id="fw-pause" type="button" disabled>Pause</button>
            <button class="button" id="fw-cancel" type="button" disabled>Cancel</button>
            <label><input type="checkbox" id="fw-toggle-all"> Select all</label>
            <span style="margin-left:auto">Showing <?php echo esc_html($showing); ?></span>
            <div style="display:flex;align-items:center;gap:10px;">
                <progress id="fw-progress" value="0" max="100" style="width:240px;"></progress>
                <span id="fw-progress-text">0/0</span>
            </div>
        </div>
        <div id="fw-log" style="max-height:220px;overflow:auto;border:1px solid #e5e5e5;padding:8px;margin-top:10px;background:#fcfcfc;font-family:monospace;"></div>
        <script>
        (function(){
            const ajaxURL = <?php echo json_encode($ajax_url); ?>;
            const nonce = <?php echo json_encode($ajax_nonce); ?>;
            const t = document.getElementById('fw-toggle-all');
            const startBtn = document.getElementById('fw-start-import');
            const pauseBtn = document.getElementById('fw-pause');
            const cancelBtn = document.getElementById('fw-cancel');
            const bar = document.getElementById('fw-progress');
            const txt = document.getElementById('fw-progress-text');
            const log = document.getElementById('fw-log');
            if (t) t.addEventListener('change', ()=>{
                document.querySelectorAll('input[name="fw_selected[]"]').forEach(cb=>cb.checked=t.checked);
            });
            let queue=[], total=0, done=0, paused=false, cancelled=false, controller=null;
            function logLine(s){ const d=document.createElement('div'); d.textContent=s; log.appendChild(d); log.scrollTop=log.scrollHeight; }
            function disableInputs(disabled){
                document.querySelectorAll('input[name="fw_selected[]"]').forEach(cb=>cb.disabled=disabled);
                if (t) t.disabled = disabled;
            }
            function withTimeout(resource, options={}){
                const timeout = options.timeout || 240000;
                controller = new AbortController();
                const id = setTimeout(()=>controller.abort(), timeout);
                return fetch(resource, { ...options, signal: controller.signal }).finally(()=>clearTimeout(id));
            }
            async function runQueue(){
                pauseBtn.disabled=false; cancelBtn.disabled=false;
                while(queue.length && !cancelled){
                    if (paused){ await new Promise(r=>setTimeout(r,400)); continue; }
                    const url = queue.shift();
                    logLine('Importing: ' + url);
                    try {
                        const fd = new FormData();
                        fd.append('action','fw_import_one'); fd.append('nonce', nonce); fd.append('url', url);
                        const res = await withTimeout(ajaxURL,{method:'POST',credentials:'same-origin',body:fd,timeout:240000});
                        let json=null; try{ json=await res.json(); }catch(e){}
                        if (json && json.success){ logLine('  ✓ Done'); }
                        else { logLine('  ✖ ' + (json && json.data && json.data.error ? json.data.error : 'Failed')); }
                    } catch(e){ logLine('  ✖ Error: ' + (e && e.message?e.message:e)); }
                    done++; bar.value=done; txt.textContent = done + '/' + total;
                    await new Promise(r=>setTimeout(r,250));
                }
                pauseBtn.disabled=true; cancelBtn.disabled=true; startBtn.disabled=false; disableInputs(false);
                logLine(cancelled ? 'Cancelled.' : 'Finished.');
            }
            startBtn && startBtn.addEventListener('click', ()=>{
                const selected = Array.from(document.querySelectorAll('input[name="fw_selected[]"]:checked')).map(cb=>cb.value);
                if (!selected.length){ alert('Select at least one item on this page.'); return; }
                disableInputs(true); startBtn.disabled=true;
                paused=false; cancelled=false; queue=selected.slice(); total=queue.length; done=0;
                bar.max=total; bar.value=0; txt.textContent='0/'+total; log.innerHTML='';
                runQueue();
            });
            pauseBtn && pauseBtn.addEventListener('click', ()=>{ paused=!paused; pauseBtn.textContent = paused?'Resume':'Pause'; if(!paused) runQueue(); });
            cancelBtn && cancelBtn.addEventListener('click', ()=>{ cancelled=true; try{ if(controller) controller.abort(); }catch(e){} });
        })();
        </script>
        <?php
    }

    public function page_import(){
        if (!current_user_can('manage_options')) return;

        $sitemap_url = get_option(self::OPTION_SITEMAP, '');
        $rows = get_transient(self::TRANSIENT_LAST_URLS);
        if (!is_array($rows)) $rows = [];

        $cats_map = [];
        foreach ($rows as $r){
            $pred = $this->predict_category_from_url($r['loc']);
            $pred = $pred ?: 'Uncategorized';
            $cats_map[$pred] = true;
        }
        $all_cats = array_keys($cats_map);
        sort($all_cats);

        $filter_cat = isset($_GET['fw_cat']) ? sanitize_text_field(wp_unslash($_GET['fw_cat'])) : '';
        if ($filter_cat){
            $rows = array_values(array_filter($rows, function($r) use ($filter_cat){
                $pred = $this->predict_category_from_url($r['loc']);
                if (!$pred) $pred = 'Uncategorized';
                return strcasecmp($pred, $filter_cat)===0;
            }));
        }

        $per_page = 50;
        $total = count($rows);
        $current = isset($_GET['fw_page']) ? max(1, (int)$_GET['fw_page']) : 1;
        $pages = max(1, (int)ceil($total / max(1,$per_page)));
        if ($current > $pages) $current = $pages;
        $offset = ($current-1)*$per_page;
        $page_rows = array_slice($rows, $offset, $per_page);

        $showing = $total ? ($offset+1) . '–' . min($offset + $per_page, $total) : '0 of 0';
        ?>
        <div class="wrap">
            <h1>FranksWaffle Blog Importer</h1>
            <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:12px;">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="flex:1 1 560px">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <input type="hidden" name="action" value="fw_load_sitemap">
                    <label for="fw_sitemap_url"><strong>Sitemap URL</strong></label>
                    <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap">
                        <input type="url" id="fw_sitemap_url" name="fw_sitemap_url" value="<?php echo esc_attr($sitemap_url); ?>" size="70" placeholder="https://example.com/sitemap.xml" required>
                        <button class="button button-primary" type="submit">Load Sitemap</button>
                    </div>
                </form>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="flex:1 1 560px">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <input type="hidden" name="action" value="fw_add_urls">
                    <label for="fw_manual_urls"><strong>Manual Links (one URL per line)</strong></label>
                    <textarea id="fw_manual_urls" name="fw_manual_urls" rows="3" style="width:100%" placeholder="https://site.com/page-1
https://site.com/page-2"></textarea>
                    <p style="margin-top:6px;display:flex;gap:8px;flex-wrap:wrap;">
                        <button class="button">Add to list</button>
                    </p>
                </form>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="flex:1 1 560px">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <input type="hidden" name="action" value="fw_import_now">
                    <label for="fw_manual_now"><strong>Import These Links Now (one URL per line)</strong></label>
                    <textarea id="fw_manual_now" name="fw_manual_now" rows="3" style="width:100%" placeholder="https://site.com/page-1
https://site.com/page-2"></textarea>
                    <div style="margin-top:6px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                        <label>Amazon tag</label><input type="text" name="fw_amz_tag" value="<?php echo esc_attr(get_option(self::OPTION_AMZ_TAG,'frankswaffle-21')); ?>" placeholder="frankswaffle-21">
                        <button class="button button-primary">Import Now</button>
                    </div>
                </form>
            </div>

            <div style="margin:6px 0">
                <label><strong>Filter by category</strong></label>
                <select onchange="location.href='<?php echo esc_url(remove_query_arg(['fw_page'], $_SERVER['REQUEST_URI'])); ?>&fw_cat='+encodeURIComponent(this.value)">
                    <option value="">All</option>
                    <?php foreach($all_cats as $c): ?>
                    <option value="<?php echo esc_attr($c); ?>" <?php selected(isset($_GET['fw_cat'])?$_GET['fw_cat']:'', $c); ?>><?php echo esc_html($c); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php
            echo $this->pager_links($current, $pages);
            $this->sticky_bar($showing);
            ?>

            <table class="widefat striped" style="margin-top:10px;">
                <thead><tr><th style="width:40px;">Select</th><th>URL</th><th>Category (predicted)</th><th>Last Modified</th></tr></thead>
                <tbody>
                <?php foreach ($page_rows as $r):
                    $loc = esc_url($r['loc']);
                    $pred = $this->predict_category_from_url($r['loc']);
                    $pred_disp = $pred ? $pred : 'Uncategorized'; ?>
                    <tr>
                        <td><input type="checkbox" name="fw_selected[]" value="<?php echo $loc; ?>"></td>
                        <td><?php echo $loc; ?></td>
                        <td><?php echo esc_html($pred_disp); ?></td>
                        <td><?php echo isset($r['lastmod']) ? esc_html($r['lastmod']) : ''; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php echo $this->pager_links($current, $pages); ?>
        </div>
        <?php
    }

    public function page_links(){
        if (!current_user_can('manage_options')) return;
        $tag = get_option(self::OPTION_AMZ_TAG, 'frankswaffle-21');
        $rules = get_option(self::OPTION_LINK_RULES, []);
        if (!is_array($rules)) $rules = [];
        $text = get_option(self::OPTION_TEXT_RULES, []);
        if (!is_array($text)) $text = [];
        ?>
        <div class="wrap">
            <h1>Link & Amazon Tools</h1>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field(self::NONCE); ?>
                <input type="hidden" name="action" value="fw_save_link_rules">
                <table class="form-table">
                    <tr>
                        <th><label for="fw_amz_tag">Amazon affiliate tag</label></th>
                        <td><input type="text" id="fw_amz_tag" name="fw_amz_tag" value="<?php echo esc_attr($tag); ?>" class="regular-text"></td>
                    </tr>
                </table>
                <h2>Link rules</h2>
                <table class="widefat striped">
                    <thead><tr><th>Find</th><th>Replace</th><th>Remove?</th></tr></thead>
                    <tbody id="fw-rules-body">
                        <?php if (empty($rules)): ?>
                            <tr>
                                <td><input type="text" name="rules[0][find]" style="width:100%" placeholder="example.com"></td>
                                <td><input type="url" name="rules[0][replace]" style="width:100%" placeholder="https://frankswaffle.com/link"></td>
                                <td><input type="checkbox" name="rules[0][remove]" value="1"></td>
                            </tr>
                        <?php else: $i=0; foreach ($rules as $r): ?>
                            <tr>
                                <td><input type="text" name="rules[<?php echo $i; ?>][find]" value="<?php echo esc_attr($r['find']??''); ?>" style="width:100%"></td>
                                <td><input type="url" name="rules[<?php echo $i; ?>][replace]" value="<?php echo esc_attr($r['replace']??''); ?>" style="width:100%"></td>
                                <td><input type="checkbox" name="rules[<?php echo $i; ?>][remove]" value="1" <?php checked(!empty($r['remove']),true); ?>></td>
                            </tr>
                        <?php $i++; endforeach; endif; ?>
                    </tbody>
                </table>

                <h2 style="margin-top:20px;">Body text replacements</h2>
                <table class="widefat striped">
                    <thead><tr><th>Find</th><th>Replace</th></tr></thead>
                    <tbody id="fw-text-body">
                        <?php if (empty($text)): ?>
                            <tr><td><input type="text" name="text_rules[0][find]" value="BestReviews" style="width:100%"></td><td><input type="text" name="text_rules[0][replace]" value="FranksWaffle" style="width:100%"></td></tr>
                        <?php else: $j=0; foreach ($text as $t): ?>
                            <tr><td><input type="text" name="text_rules[<?php echo $j; ?>][find]" value="<?php echo esc_attr($t['find']??''); ?>" style="width:100%"></td><td><input type="text" name="text_rules[<?php echo $j; ?>][replace]" value="<?php echo esc_attr($t['replace']??''); ?>" style="width:100%"></td></tr>
                        <?php $j++; endforeach; endif; ?>
                    </tbody>
                </table>

                <p style="margin-top:10px;">
                    <button type="button" class="button" id="fw-add-rule">Add link rule</button>
                    <button type="button" class="button" id="fw-add-text">Add text rule</button>
                    <button class="button button-primary">Save</button>
                </p>
            </form>

            <script>
                (function(){
                    const rb=document.getElementById('fw-rules-body');
                    const addRule=document.getElementById('fw-add-rule');
                    if (addRule) addRule.addEventListener('click',function(){
                        const i=rb.querySelectorAll('tr').length;
                        const tr=document.createElement('tr');
                        tr.innerHTML=`<td><input type="text" name="rules[${i}][find]" style="width:100%"></td>
                                      <td><input type="url" name="rules[${i}][replace]" style="width:100%"></td>
                                      <td><input type="checkbox" name="rules[${i}][remove]" value="1"></td>`;
                        rb.appendChild(tr);
                    });
                    const tb=document.getElementById('fw-text-body');
                    const addText=document.getElementById('fw-add-text');
                    if (addText) addText.addEventListener('click',function(){
                        const i=tb.querySelectorAll('tr').length;
                        const tr=document.createElement('tr');
                        tr.innerHTML=`<td><input type="text" name="text_rules[${i}][find]" style="width:100%"></td>
                                      <td><input type="text" name="text_rules[${i}][replace]" style="width:100%"></td>`;
                        tb.appendChild(tr);
                    });
                })();
            </script>
        </div>
        <?php
    }

    public function page_amazon_links(){
        if (!current_user_can('manage_options')) return;
        $scope = isset($_GET['scope']) ? sanitize_text_field(wp_unslash($_GET['scope'])) : 'imported';
        $per_page = 50;
        $current = isset($_GET['fw_page']) ? max(1,(int)$_GET['fw_page']) : 1;
        $site_tag = get_option(self::OPTION_AMZ_TAG,'frankswaffle-21');

        $args = [
            'post_type'=>'post','post_status'=>['publish','draft','pending','future','private'],
            'posts_per_page'=>-1,'fields'=>'ids',
        ];
        if ($scope!=='all') $args['meta_query'] = [['key'=>self::META_SOURCE,'compare'=>'EXISTS']];
        $q = new WP_Query($args);

        $links = []; $tags = [];
        if ($q->have_posts()){
            foreach ($q->posts as $pid){
                $html = get_post_field('post_content',$pid);
                if (!$html) continue;
                if (preg_match_all('#<a[^>]+href=["\'](https?://(?:www\.)?amazon\.[^"\']+)["\'][^>]*>(.*?)</a>#is',$html,$m,PREG_SET_ORDER)){
                    foreach ($m as $row){
                        $u = html_entity_decode($row[1]);
                        $text = trim(strip_tags($row[2]));
                        $links[$u] = $links[$u] ?? ['text'=>$text,'count'=>0];
                        $links[$u]['count']++;

                        $tag = '';
                        $parts = parse_url($u);
                        if (!empty($parts['query'])){
                            parse_str($parts['query'],$qv);
                            if (!empty($qv['tag'])) $tag = $qv['tag'];
                        }
                        if ($tag!==''){
                            $tags[$tag] = isset($tags[$tag]) ? $tags[$tag]+1 : 1;
                        } else {
                            $tags['(none)'] = isset($tags['(none)']) ? $tags['(none)']+1 : 1;
                        }
                    }
                }
            }
        }
        $all = [];
        foreach ($links as $u=>$meta){ $all[] = ['url'=>$u,'text'=>$meta['text'],'count'=>$meta['count']]; }
        usort($all,function($a,$b){ return $b['count'] - $a['count']; });

        $total = count($all);
        $pages = max(1,(int)ceil($total / $per_page));
        if ($current>$pages) $current=$pages;
        $offset = ($current-1)*$per_page;
        $page_rows = array_slice($all,$offset,$per_page);
        ?>
        <div class="wrap">
            <h1>Amazon Links</h1>

            <div class="card" style="max-width:840px;padding:12px 16px;margin:10px 0;">
                <h2 class="title">Tag audit</h2>
                <p>Detected tags across your posts (scope: <strong><?php echo esc_html($scope); ?></strong>):</p>
                <ul>
                    <?php foreach ($tags as $tg=>$ct): ?>
                        <li><code><?php echo esc_html($tg); ?></code> — <?php echo (int)$ct; ?> link(s)</li>
                    <?php endforeach; ?>
                </ul>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <?php wp_nonce_field(self::NONCE); ?>
                    <input type="hidden" name="action" value="fw_retag_by_tag">
                    <input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
                    <label>Change all links with tag:</label>
                    <input type="text" name="oldtag" placeholder="old-tag-or-(none)">
                    <label>to:</label>
                    <input type="text" name="newtag" value="<?php echo esc_attr($site_tag); ?>">
                    <button class="button button-primary">Retag</button>
                    <span style="opacity:.7">(use <code>(none)</code> to add a tag where missing)</span>
                </form>
            </div>

            <p>Scope: 
                <a class="button <?php echo $scope==='imported'?'button-primary':''; ?>" href="<?php echo esc_url(add_query_arg(['scope'=>'imported','fw_page'=>1])); ?>">Imported posts</a>
                <a class="button <?php echo $scope==='all'?'button-primary':''; ?>" href="<?php echo esc_url(add_query_arg(['scope'=>'all','fw_page'=>1])); ?>">All posts</a>
            </p>
            <p><?php echo esc_html($total); ?> unique Amazon links found.</p>
            <?php echo $this->pager_links($current,$pages); ?>
            <table class="widefat striped">
                <thead><tr><th>#</th><th>Amazon URL</th><th>Anchor text / Guess</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php $i=$offset+1; foreach ($page_rows as $row): 
                        $q = urlencode($row['text'] ?: basename(parse_url($row['url'],PHP_URL_PATH)));
                        $search = 'https://www.amazon.co.uk/s?k='.$q;
                    ?>
                    <tr>
                        <td><?php echo (int)$i++; ?></td>
                        <td style="word-break:break-all"><a href="<?php echo esc_url($row['url']); ?>" target="_blank"><?php echo esc_html($row['url']); ?></a><br><small><?php echo (int)$row['count']; ?> occurrence(s)</small></td>
                        <td><?php echo esc_html($row['text'] ?: '(no anchor text)'); ?></td>
                        <td>
                            <a class="button" target="_blank" href="<?php echo esc_url($search); ?>">Search Amazon UK</a>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;">
                                <?php wp_nonce_field(self::NONCE); ?>
                                <input type="hidden" name="action" value="fw_replace_amz">
                                <input type="hidden" name="scope" value="<?php echo esc_attr($scope); ?>">
                                <input type="hidden" name="old" value="<?php echo esc_attr($row['url']); ?>">
                                <input type="url" required name="new" placeholder="Paste new Amazon URL" style="min-width:360px">
                                <button class="button button-primary">Replace everywhere</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php echo $this->pager_links($current,$pages); ?>
        </div>
        <?php
    }

    public function load_sitemap(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        $url = isset($_POST['fw_sitemap_url']) ? esc_url_raw($_POST['fw_sitemap_url']) : '';
        if (!$url){ wp_safe_redirect(admin_url('admin.php?page=fw-importer')); exit; }
        update_option(self::OPTION_SITEMAP, $url);
        $rows = $this->parse_sitemap($url);
        set_transient(self::TRANSIENT_LAST_URLS, $rows, DAY_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=fw-importer')); exit;
    }

    public function add_manual_urls(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        $txt = isset($_POST['fw_manual_urls']) ? wp_unslash($_POST['fw_manual_urls']) : '';
        $rows = get_transient(self::TRANSIENT_LAST_URLS);
        if (!is_array($rows)) $rows = [];
        $count=0;
        if ($txt){
            $lines = preg_split('/\r?\n/',$txt);
            foreach ($lines as $ln){
                $u = trim($ln);
                if (!$u) continue;
                if (!preg_match('#^https?://#i', $u)) continue;
                $rows[] = ['loc'=>$u, 'lastmod'=>''];
                $count++;
            }
        }
        set_transient(self::TRANSIENT_LAST_URLS, $rows, DAY_IN_SECONDS);
        wp_safe_redirect(add_query_arg('added',$count, admin_url('admin.php?page=fw-importer'))); exit;
    }

    public function import_now(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        $txt = isset($_POST['fw_manual_now']) ? wp_unslash($_POST['fw_manual_now']) : '';
        $tag = isset($_POST['fw_amz_tag']) ? sanitize_text_field(wp_unslash($_POST['fw_amz_tag'])) : get_option(self::OPTION_AMZ_TAG,'frankswaffle-21');
        $ok=0;
        if ($txt){
            $lines = preg_split('/\r?\n/',$txt);
            foreach ($lines as $ln){
                $u = trim($ln);
                if (!$u || !preg_match('#^https?://#i',$u)) continue;
                $res = $this->import_one($u, ['amazon_tag'=>$tag]);
                if ($res===true) $ok++;
            }
        }
        wp_safe_redirect(add_query_arg('imported_now',$ok, admin_url('admin.php?page=fw-importer'))); exit;
    }

    public function save_link_rules(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        if (isset($_POST['fw_amz_tag'])) {
            update_option(self::OPTION_AMZ_TAG, sanitize_text_field(wp_unslash($_POST['fw_amz_tag'])));
        }
        $rules = isset($_POST['rules']) ? (array) $_POST['rules'] : [];
        $norm = [];
        foreach ($rules as $r){
            $find = isset($r['find']) ? trim(wp_unslash($r['find'])) : '';
            $rep  = isset($r['replace']) ? trim(wp_unslash($r['replace'])) : '';
            $rem  = !empty($r['remove']);
            if ($find==='' || strlen($find)<4 || !preg_match('#[./]#',$find)) continue; // guard
            $norm[] = ['find'=>$find, 'replace'=>$rep, 'remove'=>$rem];
        }
        update_option(self::OPTION_LINK_RULES, $norm);
        $text = isset($_POST['text_rules']) ? (array) $_POST['text_rules'] : [];
        $tn = [];
        foreach ($text as $t){
            $f = isset($t['find']) ? trim(wp_unslash($t['find'])) : '';
            $r = isset($t['replace']) ? trim(wp_unslash($t['replace'])) : '';
            if ($f==='') continue;
            $tn[] = ['find'=>$f, 'replace'=>$r];
        }
        update_option(self::OPTION_TEXT_RULES, $tn);
        wp_safe_redirect(admin_url('admin.php?page=fw-link-tools')); exit;
    }

    public function run_link_rules(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        $scope = isset($_POST['scope']) ? sanitize_text_field(wp_unslash($_POST['scope'])) : 'imported';
        $args = [
            'post_type'=>'post','post_status'=>['publish','draft','pending','future','private'],
            'posts_per_page'=>-1,'fields'=>'ids',
        ];
        if ($scope!=='all'){
            $args['meta_query'] = [['key'=>self::META_SOURCE,'compare'=>'EXISTS']];
        }
        $q = new WP_Query($args);
        $updated = 0;
        if ($q->have_posts()){
            foreach ($q->posts as $pid){
                $content = get_post_field('post_content',$pid);
                $new = $this->retag_amazon_html($content);
                $new = $this->apply_text_rules($new);
                $new = $this->apply_link_rules($new);
                $new = $this->cleanup_byline_dates($new);
                $new = $this->shape_expert_tips($new);
                if ($new!==$content){
                    wp_update_post(['ID'=>$pid,'post_content'=>$new]);
                    $updated++;
                }
            }
        }
        wp_safe_redirect(add_query_arg('updated',$updated,admin_url('admin.php?page=fw-link-tools'))); exit;
    }

    public function replace_amz(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        $old = isset($_POST['old']) ? esc_url_raw(wp_unslash($_POST['old'])) : '';
        $new = isset($_POST['new']) ? esc_url_raw(wp_unslash($_POST['new'])) : '';
        $scope = isset($_POST['scope']) ? sanitize_text_field(wp_unslash($_POST['scope'])) : 'imported';
        if (!$old || !$new){ wp_safe_redirect(wp_get_referer()); exit; }
        $args = [
            'post_type'=>'post','post_status'=>['publish','draft','pending','future','private'],
            'posts_per_page'=>-1,'fields'=>'ids',
        ];
        if ($scope!=='all') $args['meta_query'] = [['key'=>self::META_SOURCE,'compare'=>'EXISTS']];
        $q = new WP_Query($args);
        $count=0;
        if ($q->have_posts()){
            foreach ($q->posts as $pid){
                $content = get_post_field('post_content',$pid);
                $rep = str_replace($old,$new,$content);
                if ($rep!==$content){
                    $rep = $this->apply_link_rules($rep);
                    wp_update_post(['ID'=>$pid,'post_content'=>$rep]);
                    $count++;
                }
            }
        }
        wp_safe_redirect(add_query_arg(['replaced'=>$count], admin_url('admin.php?page=fw-amazon-links&scope='.$scope))); exit;
    }

    public function retag_by_tag(){
        if (!current_user_can('manage_options')) wp_die('Forbidden');
        check_admin_referer(self::NONCE);
        $scope = isset($_POST['scope']) ? sanitize_text_field(wp_unslash($_POST['scope'])) : 'imported';
        $old = isset($_POST['oldtag']) ? sanitize_text_field(wp_unslash($_POST['oldtag'])) : '';
        $new = isset($_POST['newtag']) ? sanitize_text_field(wp_unslash($_POST['newtag'])) : '';
        if ($new===''){ wp_safe_redirect(wp_get_referer()); exit; }

        $args = [
            'post_type'=>'post','post_status'=>['publish','draft','pending','future','private'],
            'posts_per_page'=>-1,'fields'=>'ids',
        ];
        if ($scope!=='all') $args['meta_query'] = [['key'=>self::META_SOURCE,'compare'=>'EXISTS']];
        $q = new WP_Query($args);
        $changed = 0;
        if ($q->have_posts()){
            foreach ($q->posts as $pid){
                $content = get_post_field('post_content',$pid);
                $updated = $this->retag_amazon_html($content, $old, $new);
                $updated = $this->apply_link_rules($updated); // ensure bestrevie.ws removed
                if ($updated!==$content){
                    wp_update_post(['ID'=>$pid,'post_content'=>$updated]);
                    $changed++;
                }
            }
        }
        wp_safe_redirect(add_query_arg(['retagged'=>$changed], admin_url('admin.php?page=fw-amazon-links&scope='.$scope))); exit;
    }

    public function ajax_import_one(){
        if (!current_user_can('manage_options')) wp_send_json_error(['error'=>'forbidden'], 403);
        check_ajax_referer(self::NONCE, 'nonce');
        @set_time_limit(300); @ini_set('max_execution_time','300');
        $url = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';
        if (!$url) wp_send_json_error(['error'=>'no url']);
        $ok = $this->import_one($url);
        if ($ok===true) wp_send_json_success(['ok'=>1]);
        wp_send_json_error(['error'=> is_string($ok)?$ok:'failed']);
    }

    private function parse_sitemap($url, $depth=0){
        if ($depth>2) return [];
        $res = wp_remote_get($url, ['timeout'=>25]);
        if (is_wp_error($res)) { $res = wp_remote_get($url, ['timeout'=>25]); } // fix typo fallback
        if (is_wp_error($res)) return [];
        $body = wp_remote_retrieve_body($res);
        if (!$body) return [];
        if (function_exists('gzdecode') && substr($url,-3)==='.gz'){
            $dec = @gzdecode($body); if ($dec!==false) $body=$dec;
        }
        libxml_use_internal_errors(true);
        $xml = @simplexml_load_string($body);
        if (!$xml) return [];
        $rows = [];
        if ($xml->getName()==='sitemapindex'){
            foreach ($xml->sitemap as $sm){
                $loc=(string)$sm->loc; if ($loc) $rows = array_merge($rows, $this->parse_sitemap($loc,$depth+1));
            }
            return $rows;
        }
        foreach ($xml->url as $u){
            $loc=(string)$u->loc; if (!$loc) continue;
            $last=(string)$u->lastmod;
            $rows[]=['loc'=>$loc,'lastmod'=>$last];
        }
        return $rows;
    }

    private function import_one($url, $opts = []){
        $existing = $this->get_post_by_source($url);
        if ($existing) return true;

        $resp = wp_remote_get($url, ['timeout'=>35,'redirection'=>5,'headers'=>['User-Agent'=>'Mozilla/5.0','Referer'=>$url]]);
        if (is_wp_error($resp)) return 'HTTP error';
        $html = wp_remote_retrieve_body($resp);
        if (!$html) return 'Empty response';

        $title = $this->make_title($html);
        $meta = $this->meta_description($html);
        $site = $this->site_name($html);
        $title = $this->scrub_title($title,$site);
        $meta = $this->scrub_title($meta,$site);

        $content = $this->extract_main($html, $url);
        $content = $this->strip_first_h1($content);
        $content = $this->cleanup_byline_dates($content);
        $content = $this->shape_expert_tips($content);

        $items = $this->parse_top_items($html, $url);
        $table = $this->build_top_table($items);
        $grid  = $this->build_top_grid($items);
        if ($table) $content = $table . $grid . $content;
        else if ($grid) $content = $grid . $content;

        $content = $this->apply_text_rules($content);
        $content = $this->retag_amazon_html($content);
        $content = $this->apply_link_rules($content);

        // HOTLINK images inside content (no uploads)
        $content = $this->hotlink_images($content, $url);
        // add classes to "Shop Now" buttons
        $content = $this->style_shop_now($content);

        $cat_name = $this->predict_category_from_url($url);
        $cat_id = $cat_name ? $this->get_or_create_category($cat_name) : 0;

        $p = wp_parse_url($url);
        $last = isset($p['path']) ? basename(untrailingslashit($p['path'])) : '';
        if (!$last) $last = sanitize_title($title);
        $slug = sanitize_title($last);
        $author = $this->author_charlie();

        $post_id = wp_insert_post([
            'post_title'   => wp_strip_all_tags($title),
            'post_content' => $content,
            'post_status'  => 'draft',
            'post_type'    => 'post',
            'post_name'    => $slug,
            'post_author'  => $author,
            'post_category'=> $cat_id ? [$cat_id] : [],
            'post_excerpt' => $meta ? wp_strip_all_tags($meta) : '',
        ], true);
        if (is_wp_error($post_id)) return 'Insert failed';

        if ($meta){
            update_post_meta($post_id, '_rank_math_description', wp_strip_all_tags($meta));
            update_post_meta($post_id, '_yoast_wpseo_metadesc', wp_strip_all_tags($meta));
        }
        update_post_meta($post_id, '_yoast_wpseo_title', wp_strip_all_tags($title));
        update_post_meta($post_id, 'rank_math_title', wp_strip_all_tags($title));

        update_post_meta($post_id, self::META_SOURCE, esc_url_raw($url));
        update_post_meta($post_id, self::META_IMPORTED, 1);

        return true;
    }

    private function author_charlie(){
        $u = get_user_by('login','charlie');
        if ($u && !is_wp_error($u)) return (int)$u->ID;
        $users = get_users(['search'=>'Charlie','search_columns'=>['display_name','user_nicename','user_login'],'number'=>1]);
        if (!empty($users)) return (int)$users[0]->ID;
        return (int)(get_current_user_id() ?: 1);
    }

    private function get_post_by_source($url){
        $q = new WP_Query([
            'post_type'=>'post', 'post_status'=>['any'], 'meta_key'=>self::META_SOURCE, 'meta_value'=>$url, 'fields'=>'ids', 'posts_per_page'=>1
        ]);
        return $q->have_posts() ? (int)$q->posts[0] : 0;
    }

    private function site_name($html){
        if (preg_match('/<meta\s+property=["\']og:site_name["\']\s+content=["\']([^"\']+)["\']\s*\/?>/i',$html,$m)) return trim($m[1]);
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is',$html,$m)){
            $t=trim(html_entity_decode($m[1],ENT_QUOTES));
            $parts=preg_split('/\s*[-–|»]\s*/',$t);
            return trim(end($parts));
        }
        return '';
    }
    private function make_title($html){
        foreach (['og:title','twitter:title'] as $p){
            if (preg_match('/<meta[^>]+property=["\']'.$p.'["\'][^>]+content=["\']([^"\']+)["\']/i',$html,$m)) return trim(html_entity_decode($m[1],ENT_QUOTES));
            if (preg_match('/<meta[^>]+name=["\']'.$p.'["\'][^>]+content=["\']([^"\']+)["\']/i',$html,$m)) return trim(html_entity_decode($m[1],ENT_QUOTES));
        }
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is',$html,$m)) return trim(html_entity_decode($m[1],ENT_QUOTES));
        return 'Imported Post';
    }
    private function scrub_title($t,$site){
        $t = html_entity_decode($t,ENT_QUOTES);
        $brands = ['BestReviews','Best Review','BestReviews.com','FranksWaffle'];
        if ($site) $brands[]=$site;
        foreach($brands as $b){ $t=preg_replace('/\b'.preg_quote($b,'/').'\b/i','',$t); }
        $months='(Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|Jun(?:e)?|Jul(?:y)?|Aug(?:ust)?|Sep(?:t|tember)?|Oct(?:ober)?|Nov(?:ember)?)';
        $t=preg_replace('/\b'.$months.'\b\.?,?\s*(\d{1,2})?,?\s*(\d{4})/i','',$t);
        $t=preg_replace('/\b(20\d{2}|19\d{2})\b/','',$t);
        $parts=preg_split('/\s*[-–|»]\s*/',$t,-1,PREG_SPLIT_NO_EMPTY);
        if (empty($parts)) return trim($t);
        usort($parts,function($a,$b){return strlen($b)-strlen($a);});
        $clean=trim($parts[0]);
        $clean=preg_replace('/\s{2,}/',' ',$clean);
        return trim($clean," -–—");
    }
    private function meta_description($html){
        foreach (['og:description','twitter:description','description'] as $p){
            if (preg_match('/<meta[^>]+(?:name|property)=["\']'.$p.'["\'][^>]+content=["\']([^"\']+)["\']/i',$html,$m)) return trim(html_entity_decode($m[1],ENT_QUOTES));
        }
        if (preg_match('/"description"\s*:\s*"([^"]+)"/i',$html,$m)) return trim(html_entity_decode($m[1],ENT_QUOTES));
        return '';
    }

    private function strip_first_h1($html){
        return preg_replace('/<h1[^>]*>.*?<\/h1>/is','',$html,1);
    }

    private function extract_main($html, $url){
        $clean = preg_replace('#<(script|style)[^>]*>.*?</\1>#is','',$html);
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$clean);
        if (!$loaded) return wp_kses_post($clean);

        $xpath = new DOMXPath($dom);
        $candidates = [];
        $queries = [
            "//article",
            "//*[@itemprop='articleBody']",
            "//*[contains(concat(' ',normalize-space(@class),' '),' entry-content ')]",
            "//*[contains(concat(' ',normalize-space(@class),' '),' post-content ')]",
            "//*[contains(concat(' ',normalize-space(@class),' '),' article-content ')]",
            "//*[contains(concat(' ',normalize-space(@class),' '),' content-body ')]",
            "//main//div[count(.//p) > 2]",
        ];
        foreach ($queries as $q){
            foreach ($xpath->query($q) as $n){ $candidates[]=$n; }
        }
        if (empty($candidates)){
            $paras = $xpath->query('//p');
            $best = null; $bestScore=0;
            foreach ($paras as $pnode){
                $score = substr_count($dom->saveHTML($pnode->parentNode), '<p');
                if ($score>$bestScore){ $best=$pnode->parentNode; $bestScore=$score; }
            }
            if ($best) $candidates[]=$best;
        }
        if (empty($candidates)) return wp_kses_post($clean);

        usort($candidates,function($a,$b) use ($dom){
            return strlen($dom->saveHTML($b)) - strlen($dom->saveHTML($a));
        });
        $main = $candidates[0];

        foreach ($xpath->query('.//*[contains(@class,"author") or contains(@class,"byline") or contains(@class,"written-by") or contains(@class,"post-meta") or contains(@class,"meta") or contains(@class,"subscribe") or contains(@class,"newsletter") or contains(@class,"breadcrumbs") or contains(@class,"share") or contains(@class,"social")]', $main) as $rm){
            $txt = strtolower(strip_tags($dom->saveHTML($rm)));
            if (strpos($txt,'written by')!==false || strpos($txt,'fact-check')!==false || strpos($txt,'updated')!==false || strpos($txt,'share')!==false){
                if ($rm->parentNode) $rm->parentNode->removeChild($rm);
            }
        }
        foreach ($xpath->query('.//header|.//footer|.//nav|.//aside', $main) as $rm){
            if ($rm->parentNode) $rm->parentNode->removeChild($rm);
        }

        foreach ($xpath->query('.//noscript', $main) as $ns){
            $htmlNS = $dom->saveHTML($ns);
            if (preg_match('#<img[^>]+>#i', $htmlNS)){
                $frag = $dom->createDocumentFragment();
                $frag->appendXML($htmlNS);
                $nsparent = $ns->parentNode;
                $nsparent->replaceChild($frag, $ns);
            } else {
                if ($ns->parentNode) $ns->parentNode->removeChild($ns);
            }
        }

        foreach ($xpath->query('.//amp-img', $main) as $ai){
            $img = $dom->createElement('img');
            foreach (['src','alt','width','height','srcset'] as $k){
                if ($ai->hasAttribute($k)) $img->setAttribute($k, $ai->getAttribute($k));
            }
            $ai->parentNode->replaceChild($img,$ai);
        }

        $html_out = $dom->saveHTML($main);

        $allowed = wp_kses_allowed_html('post');
        $allowed['a']=['href'=>true,'target'=>true,'rel'=>true,'title'=>true,'class'=>true];
        $allowed['img']=['src'=>true,'alt'=>true,'width'=>true,'height'=>true,'srcset'=>true,'sizes'=>true,'loading'=>true,'class'=>true,'style'=>true];
        $allowed['iframe']=['src'=>true,'width'=>true,'height'=>true,'allow'=>true,'allowfullscreen'=>true,'frameborder'=>true];
        $allowed['figcaption']=['class'=>true];
        $allowed['figure']=['class'=>true,'style'=>true];
        $allowed['table']=['class'=>true,'style'=>true];
        $allowed['thead']=[]; $allowed['tbody']=[]; $allowed['tr']=[]; $allowed['td']=['colspan'=>true,'rowspan'=>true,'class'=>true,'style'=>true]; $allowed['th']=['scope'=>true,'class'=>true,'style'=>true];
        $allowed['div']=['class'=>true,'style'=>true];
        $allowed['span']=['class'=>true,'style'=>true];
        $allowed['picture']=['class'=>true];
        $allowed['source']=['srcset'=>true,'media'=>true,'type'=>true];
        $allowed['noscript']=[];
        return wp_kses($html_out, $allowed);
    }

    private function cleanup_byline_dates($html){
        $html = preg_replace('#<img[^>]+(avatar|gravatar)[^>]*>#i','',$html);
        $patterns = [
            '#<p[^>]*>\s*(Written by|By)\s+.*?</p>#is',
            '#<p[^>]*>.*?fact-checked.*?</p>#is',
            '#<p[^>]*>\s*Updated\s+[A-Za-z]+\s+\d{4}.*?</p>#is',
            '#<(div|span)[^>]*>\s*(Written by|By)\s+.*?</\1>#is',
            '#<(div|span)[^>]*>.*?fact-checked.*?</\1>#is',
            '#<(div|span)[^>]*>\s*Updated\s+[A-Za-z]+\s+\d{4}.*?</\1>#is',
        ];
        $html = preg_replace($patterns,'',$html);
        $html = preg_replace('#<(div|p|span)[^>]*>\s*</\1>#is','',$html);
        return $html;
    }

    private function shape_expert_tips($html){
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        if (!@$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html)) return $html;
        $xpath = new DOMXPath($dom);
        $nodes = [];
        foreach ($xpath->query('//*[contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"expert tip")]') as $n){
            $nodes[]=$n;
        }
        foreach ($nodes as $n){
            $tipText='';
            $cur=$n->nextSibling; $to_remove=[$n];
            while($cur && ( ($cur->nodeType===XML_TEXT_NODE) || trim(strip_tags($dom->saveHTML($cur)))==='' )){ $to_remove[]=$cur; $cur=$cur->nextSibling; }
            if ($cur){
                $tipText = trim(strip_tags($dom->saveHTML($cur), '<a><strong><em><b><i>'));
                $to_remove[]=$cur;
                $look=$cur->nextSibling; $k=0;
                while($look && $k<2){
                    $txt=strtolower(strip_tags($dom->saveHTML($look)));
                    if (preg_match('/\b(dr\.|md|expert|author|fact-checked)\b/',$txt)){ $to_remove[]=$look; $k++; $look=$look->nextSibling; }
                    else break;
                }
            }
            if ($tipText){
                $wrap=$dom->createElement('div');
                $wrap->setAttribute('class','fw-tip');
                $wrap->setAttribute('style','border-left:4px solid #8b5cf6;background:#f6f3ff;padding:12px 14px;border-radius:8px;margin:18px 0;');
                $strong=$dom->createElement('strong','Expert tip: ');
                $span=$dom->createElement('span',html_entity_decode(strip_tags($tipText)));
                $wrap->appendChild($strong); $wrap->appendChild($span);
                $n->parentNode->insertBefore($wrap,$n);
                foreach($to_remove as $rm){ if($rm && $rm->parentNode) $rm->parentNode->removeChild($rm); }
            }
        }
        $body = $xpath->query('//body')->item(0);
        $out=''; foreach ($body->childNodes as $child) $out.=$dom->saveHTML($child);
        return $out;
    }

    private function apply_text_rules($html){
        $rules = get_option(self::OPTION_TEXT_RULES, []);
        if (is_array($rules)){
            foreach ($rules as $r){
                $find = $r['find'] ?? ''; $rep = $r['replace'] ?? '';
                if ($find!=='') $html = str_ireplace($find, $rep, $html);
            }
        }
        return $html;
    }

    private function apply_link_rules($html){
        // Always remove bestrevie.ws links (anchor becomes plain text)
        $html = preg_replace('/<a[^>]+href=["\']https?:\/\/(?:www\.)?bestrevie\.ws\/[^"\']*["\'][^>]*>(.*?)<\/a>/is','$1',$html);
        // User-defined link rules (guarded)
        $rules = get_option(self::OPTION_LINK_RULES, []);
        if (is_array($rules)){
            foreach ($rules as $r){
                $find = trim($r['find'] ?? '');
                $rep  = trim($r['replace'] ?? '');
                $rem  = !empty($r['remove']);
                if ($find==='' || strlen($find)<4 || !preg_match('#[./]#',$find)) continue;
                if ($rem){
                    $html = preg_replace('/<a[^>]+href=["\'][^"\']*'.preg_quote($find,'/').'[^"\']*["\'][^>]*>(.*?)<\/a>/is','$1',$html);
                } elseif ($rep!==''){
                    $html = preg_replace('/(<a[^>]+href=["\'])([^"\']*'.preg_quote($find,'/').'[^"\']*)(["\'][^>]*>)/i', '$1'.esc_url_raw($rep).'$3', $html);
                }
            }
        }
        return $html;
    }

    private function retag_amazon_html($html, $oldTag = null, $newTag = null){
        $target = $newTag ?: get_option(self::OPTION_AMZ_TAG,'frankswaffle-21');
        if (!$target) return $html;
        $html = preg_replace_callback('#(<a[^>]+href=["\'])(https?://(?:www\.)?amazon\.[^"\']+)(["\'])#i', function($m) use ($oldTag,$target){
            $url = $m[2];
            $parts = wp_parse_url($url);
            $q = [];
            if (!empty($parts['query'])) parse_str($parts['query'],$q);
            if ($oldTag===null || (isset($q['tag']) && strcasecmp($q['tag'],$oldTag)===0) || ($oldTag==='(none)' && empty($q['tag']))){
                $q['tag'] = $target;
            }
            $prefix = $parts['scheme'].'://'.$parts['host'].(isset($parts['path'])?$parts['path']:'');
            $qs = http_build_query($q);
            $u2 = $prefix . ($qs ? '?'.$qs : '');
            return $m[1].$u2.$m[3];
        }, $html);
        return $html;
    }

    private function parse_top_items($html, $base){
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        if (!@$dom->loadHTML('<?xml encoding="utf-8" ?>'.preg_replace('#<(script|style)[^>]*>.*?</\1>#is','',$html))) return [];
        $xpath = new DOMXPath($dom);

        $items = [];
        foreach ($xpath->query('//a[contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"check amazon") or contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"shop now") or contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"check price")]') as $a){
            $href = $a->getAttribute('href');
            // usually product boxes, include even if non-amazon
            $section = $a->parentNode;
            for($i=0;$i<6 && $section; $i++){ if (in_array(strtolower($section->nodeName), ['section','article','div','li'])) break; $section=$section->parentNode; }
            if (!$section) $section = $a->parentNode;

            $title = '';
            foreach (['.//h2','.//h3','.//h4'] as $q){
                $n = $xpath->query($q, $section)->item(0);
                if ($n){ $title=trim(preg_replace('/\s+/', ' ', strip_tags($dom->saveHTML($n)))); break; }
            }
            if (!$title){
                $prev = $section->previousSibling; $steps=0;
                while($prev && $steps<6){ if (in_array(strtolower($prev->nodeName),['h2','h3','h4'])) { $title=trim(strip_tags($dom->saveHTML($prev))); break; } $prev=$prev->previousSibling; $steps++; }
            }
            if (!$title) $title='Top pick';

            $img='';
            $imgNode = $xpath->query('.//img',$section)->item(0);
            if ($imgNode){
                $img = $imgNode->getAttribute('src');
                if (!$img){
                    $ss = $imgNode->getAttribute('srcset');
                    if ($ss) $img=trim(explode(' ', explode(',',$ss)[0])[0]);
                }
                if (!$img){
                    foreach (['data-src','data-original','data-lazy','data-echo','data-large_image','data-img','data-url','data-thumb'] as $d){
                        if ($imgNode->hasAttribute($d)){ $img=$imgNode->getAttribute($d); break; }
                    }
                }
            }

            $badge='';
            $secText = strtolower(strip_tags($dom->saveHTML($section)));
            if (strpos($secText,'best of the best')!==false) $badge='Best of the Best';
            elseif (strpos($secText,'best bang')!==false) $badge='Best Bang for the Buck';

            $bottom='';
            foreach ($xpath->query('.//*[contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"bottom line")]', $section) as $bl){
                $n=$bl->nextSibling; while($n && trim(strip_tags($dom->saveHTML($n)))==='') $n=$n->nextSibling;
                if ($n){ $bottom = trim(strip_tags($dom->saveHTML($n))); break; }
            }

            $pros=''; $cons=''; $rating='';
            foreach ($xpath->query('.//*[contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"pros")]', $section) as $bl){
                $n=$bl->nextSibling; while($n && trim(strip_tags($dom->saveHTML($n)))==='') $n=$n->nextSibling;
                if ($n){ $pros = trim(strip_tags($dom->saveHTML($n))); break; }
            }
            foreach ($xpath->query('.//*[contains(translate(normalize-space(.),"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"cons")]', $section) as $bl){
                $n=$bl->nextSibling; while($n && trim(strip_tags($dom->saveHTML($n)))==='') $n=$n->nextSibling;
                if ($n){ $cons = trim(strip_tags($dom->saveHTML($n))); break; }
            }
            if (preg_match('/\b([0-5]\.?[0-9]?)\s*\/\s*5\b/',$secText,$m)) $rating=$m[1].'/5';

            $items[]=[
                'title'=>$title,
                'img'=>$this->resolve_url($img,$base),
                'href'=>$href,'badge'=>$badge,'bottom'=>$bottom,'pros'=>$pros,'cons'=>$cons,'rating'=>$rating
            ];
            if (count($items)>=5) break;
        }
        return $items;
    }

    private function build_top_table($items){
        if (empty($items)) return '';
        $css = '<style>
.fw-table-wrap{background:#fff;border-radius:16px;margin:6px 0 14px;box-shadow:0 1px 2px rgba(0,0,0,.03);overflow:hidden;border:1px solid #eee}
.fw-table{width:100%;border-collapse:separate;border-spacing:0}
.fw-table thead th{background:linear-gradient(90deg,#8b5cf6,#6d28d9);color:#fff;padding:10px;border:0;text-align:left}
.fw-table td{padding:10px;vertical-align:top;border-top:1px solid #f0eaff}
.fw-table tbody tr:nth-child(odd) td{background:#f6f3ff}
.fw-table img{width:110px;height:70px;object-fit:contain;background:#faf7ff;border-radius:8px}
.fw-btn{display:inline-block;padding:8px 12px;border:1px solid #3b1f6e;border-radius:10px;text-decoration:none;margin-top:4px}
.badge-soft{display:inline-block;background:#efe9ff;border:1px solid #d7c8ff;color:#3b1f6e;border-radius:999px;padding:4px 8px;font-size:12px;margin-bottom:4px}
@media(max-width:760px){ .fw-table-wrap{overflow:auto} .fw-table{min-width:860px} }
</style>';
        $out = $css.'<div class="fw-table-wrap"><table class="fw-table"><thead><tr><th>Image</th><th>Badge</th><th>Product</th><th>Snapshot</th><th>Rating</th><th>Link</th></tr></thead><tbody>';
        foreach ($items as $it){
            $out.='<tr>';
            $out.='<td>'.($it['img']?'<img src="'.esc_url($it['img']).'" alt="">':'').'</td>';
            $out.='<td>'.($it['badge']?'<span class="badge-soft">'.esc_html($it['badge']).'</span>':'').'</td>';
            $out.='<td><strong>'.esc_html($it['title']).'</strong></td>';
            $snap = [];
            if (!empty($it['bottom'])) $snap[]='<strong>Snapshot:</strong> '.esc_html($it['bottom']);
            if (!empty($it['pros']))   $snap[]='<strong>Pros:</strong> '.esc_html($it['pros']);
            if (!empty($it['cons']))   $snap[]='<strong>Cons:</strong> '.esc_html($it['cons']);
            $out.='<td>'.implode('<br>', $snap).'</td>';
            $out.='<td>'.($it['rating']?esc_html($it['rating']):'—').'</td>';
            $out.='<td><a class="fw-btn" href="'.esc_url($it['href']).'" target="_blank" rel="nofollow sponsored">Shop Now</a></td>';
            $out.='</tr>';
        }
        $out.='</tbody></table></div>';
        return $out;
    }

    private function build_top_grid($items){
        if (empty($items)) return '';
        $css = '<style>
.fw-hero{background:linear-gradient(180deg,#f6f3ff,#fff);padding:16px 18px;border-radius:16px;margin:6px 0 18px}
.fw-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:18px}
@media(max-width:1100px){.fw-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:720px){.fw-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.fw-card{background:#fff;border:1px solid #eee;border-radius:16px;box-shadow:0 1px 2px rgba(0,0,0,.03);padding:14px;text-align:center}
.fw-card img{width:100%;height:160px;object-fit:contain;background:#faf7ff;border-radius:12px}
.fw-badge{display:inline-block;background:#efe9ff;border:1px solid #d7c8ff;color:#3b1f6e;border-radius:999px;padding:4px 8px;font-size:12px;margin:6px 0 10px}
.fw-title{font-weight:600;margin:6px 0 8px}
.fw-bottom{font-size:12px;color:#333;min-height:64px}
.fw-btn{display:inline-block;margin-top:10px;padding:8px 12px;border:1px solid #3b1f6e;border-radius:10px;text-decoration:none}
</style>';
        $out = '<section class="fw-hero"><h2 class="h4" style="margin:0 0 10px">Top picks at a glance</h2>'.$css.'<div class="fw-grid">';
        foreach ($items as $it){
            $out.='<div class="fw-card">';
            if (!empty($it['img'])) $out.='<img src="'.esc_url($it['img']).'" alt="">';
            if (!empty($it['badge'])) $out.='<div class="fw-badge">'.esc_html($it['badge']).'</div>';
            $out.='<div class="fw-title">'.esc_html($it['title']).'</div>';
            if (!empty($it['bottom'])) $out.='<div class="fw-bottom">'.esc_html($it['bottom']).'</div>';
            $out.='<a class="fw-btn" href="'.esc_url($it['href']).'" target="_blank" rel="nofollow sponsored">Shop Now</a>';
            $out.='</div>';
        }
        $out.='</div></section>';
        return $out;
    }

    private function get_or_create_category($name){
        $exists = get_term_by('name',$name,'category');
        if ($exists && !is_wp_error($exists)) return (int)$exists->term_id;
        $t = wp_insert_term($name,'category');
        if (is_wp_error($t)) return 0;
        return (int)$t['term_id'];
    }
    private function predict_category_from_url($url){
        $p = wp_parse_url($url);
        if (empty($p['path'])) return '';
        $parts = array_values(array_filter(explode('/', trim($p['path'],'/'))));
        $ignore=['blog','news','posts','post','article','articles','category','tag','reviews','review'];
        foreach ($parts as $seg){
            $s = strtolower($seg);
            if (in_array($s,$ignore)) continue;
            $name = ucwords(str_replace(['-','_'],' ',$seg));
            if ($name) return $name;
        }
        return '';
    }
    private function resolve_url($src, $base){
        if (!$src) return '';
        if (strpos($src,'//')===0) return 'https:'.$src;
        if (preg_match('#^https?://#i',$src)) return $src;
        $bp = wp_parse_url($base);
        if (!$bp || empty($bp['scheme']) || empty($bp['host'])) return $src;
        $scheme = $bp['scheme']; $host = $bp['host'];
        $root = $scheme.'://'.$host;
        if (isset($bp['port'])) $root .= ':' . $bp['port'];
        if ($src[0]=='/') return $root.$src;
        $dir = rtrim(dirname($bp['path'] ?? '/'), '/');
        return $root . ($dir? $dir : '') . '/' . $src;
    }

    private function style_shop_now($html){
        return preg_replace_callback('#<a([^>]+)>(.*?)</a>#is', function($m){
            $attrs = $m[1]; $text = trim(strip_tags($m[2]));
            if (!preg_match('/^(shop now|check price|check amazon)$/i', $text)) return $m[0];
            $attrs = preg_replace('/\sclass=["\']([^"\']*)["\']/', ' class="$1 fw-shop-now btn btn-primary"', $attrs, -1, $rep);
            if (!$rep) $attrs .= ' class="fw-shop-now btn btn-primary"';
            if (!preg_match('/\starget=/i',$attrs)) $attrs .= ' target="_blank"';
            if (!preg_match('/\srel=/i',$attrs)) $attrs .= ' rel="nofollow sponsored"';
            return '<a'.$attrs.'>'.$m[2].'</a>';
        }, $html);
    }

    private function hotlink_images($html, $base){
        // Turn lazy to src, make absolute; remove width/height/loading
        $html = preg_replace_callback('#<img[^>]*>#i', function($m) use ($base){
            $tag = $m[0];
            $get = function($name) use ($tag){
                if (preg_match('/\s'.preg_quote($name,'/').'=["\']([^"\']+)["\']/', $tag, $mm)) return $mm[1];
                return '';
            };
            $src = $get('src');
            if (!$src){
                foreach (['data-src','data-original','data-lazy','data-lazy-src','data-thumb','data-echo'] as $k){
                    $v = $get($k); if ($v){ $src=$v; break; }
                }
                if (!$src){
                    $ss = $get('srcset'); if ($ss){ $first = trim(explode(',', $ss)[0]); $src = trim(preg_split('/\s+/', $first)[0]); }
                }
            }
            if ($src){
                // absolutize
                $src = $this->resolve_url($src,$base);
                // replace or add src
                if (preg_match('/\ssrc=["\']([^"\']*)["\']/', $tag)){
                    $tag = preg_replace('/\ssrc=["\']([^"\']*)["\']/', ' src="'.esc_url($src).'"', $tag);
                } else {
                    $tag = rtrim($tag,'>').' src="'.esc_url($src).'">';
                }
            }
            // strip width/height/loading
            $tag = preg_replace('/\s(width|height|loading)=["\'][^"\']*["\']/', '', $tag);
            return $tag;
        }, $html);
        // background-image inline style -> prepend <img>
        $html = preg_replace_callback('/<([a-z0-9]+)([^>]*)style=["\']([^"\']*background[^"\']*)["\']([^>]*)>/i', function($m) use ($base){
            $style = $m[3];
            if (preg_match('/url\(([^)]+)\)/i',$style,$mm)){
                $u = trim($mm[1],'"\' ');
                $abs = $this->resolve_url($u,$base);
                $img = '<img src="'.esc_url($abs).'">';
                return $img . $m[0];
            }
            return $m[0];
        }, $html);
        return $html;
    }

}
endif;

register_activation_hook(__FILE__, ['FW_Blog_Importer','activate']);
if (class_exists('FW_Blog_Importer')) new FW_Blog_Importer();
