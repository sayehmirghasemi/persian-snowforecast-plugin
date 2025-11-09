<?php
/**
 * Plugin Name: Snow Forecast FA Switcher
 * Description: اسنوفورکست را فارسی تجربه کنید
 * Version: 1.0.1
 * Author: سایه میرقاسمی
 */

if (!defined('ABSPATH')) exit;

/* ---------- cache salt (for easy clear via ?sff_clear=1) ---------- */
function sff_cache_salt(){
  $salt = get_option('sff_cache_salt');
  if(!$salt) { $salt = time(); update_option('sff_cache_salt', $salt); }
  if (isset($_GET['sff_clear']) && $_GET['sff_clear']) { $salt = time(); update_option('sff_cache_salt', $salt); }
  return $salt;
}

/* ---------- normalize elevation slug (bottom => bot) ---------- */
function sff_norm_elev($elev){
  $e = strtolower(trim($elev));
  if (in_array($e, ['top','summit']))                     return 'top';
  if (in_array($e, ['mid','middle','mid-mountain']))      return 'mid';
  if (in_array($e, ['bottom','bot','base','lower','low']))return 'bot';
  return 'mid';
}

/* ---------------- HTTP ---------------- */
function sff_http_get($url){
  $res = wp_remote_get($url, [
    'timeout'=>25,
    'headers'=>['User-Agent'=>'Mozilla/5.0 (WordPress; SFF-FA-Switcher)']
  ]);
  if (is_wp_error($res) || wp_remote_retrieve_response_code($res)!==200) return false;
  return wp_remote_retrieve_body($res);
}

/* ------------- URL & image fixes -------------- */
function sff_abs_urls($html){
  $html = preg_replace('#(src|href)="/#','${1}="https://www.snow-forecast.com/',$html);
  $html = preg_replace('#(src|href)="//#','${1}="https://',$html);
  $html = preg_replace('#url\((["\']?)/#i','url($1https://www.snow-forecast.com/',$html);
  $html = preg_replace('#url\((["\']?)//#i','url($1https://',$html);
  $html = preg_replace('/<img(?![^>]*referrerpolicy=)([^>]*)>/i','<img referrerpolicy="no-referrer"$1>',$html);
  return $html;
}

/* ------------- Extract only #wf-weatherfeed -------------- */
function sff_extract_feed($page_html){
  if (!$page_html || !class_exists('DOMDocument')) return false;
  libxml_use_internal_errors(true);
  $doc = new DOMDocument();
  $doc->loadHTML('<?xml encoding="utf-8"?>'.$page_html);
  $xp = new DOMXPath($doc);
  $node = $xp->query("//*[@id='wf-weatherfeed']")->item(0);
  return $node ? $doc->saveHTML($node) : false;
}

/* ------------- Strip unwanted parts (e.g., #wf-location) -------------- */
function sff_strip_feed_parts($html){
  if (!class_exists('DOMDocument')) return $html;
  libxml_use_internal_errors(true);
  $doc = new DOMDocument();
  $doc->loadHTML('<?xml encoding="utf-8"?><div id="wrap">'.$html.'</div>');
  $xp = new DOMXPath($doc);

  $ids = ['wf-location'];

  foreach($ids as $id){
    $nodes = $xp->query("//*[@id='$id']");
    if($nodes && $nodes->length){
      foreach (iterator_to_array($nodes) as $node){
        if($node && $node->parentNode){
          $node->parentNode->removeChild($node);
        }
      }
    }
  }

  // خروجی wrap
  $wrap = $doc->getElementById('wrap'); $out='';
  foreach ($wrap->childNodes as $c){ $out .= $doc->saveHTML($c); }
  return $out;
}

/* ------------- Persian translate (DOM-safe) -------------- */
function sff_translate_fa_dom($html){
  if (!class_exists('DOMDocument')) return $html;

  // نگاشت واژه‌های عمومی
  $map = [
    // روزها
    'Monday'=>'دوشنبه','Tuesday'=>'سه‌شنبه','Wednesday'=>'چهارشنبه','Thursday'=>'پنجشنبه','Friday'=>'جمعه','Saturday'=>'شنبه','Sunday'=>'یکشنبه',
    'Mon'=>'دوشنبه','Tue'=>'سه‌شنبه','Wed'=>'چهارشنبه','Thu'=>'پنجشنبه','Fri'=>'جمعه','Sat'=>'شنبه','Sun'=>'یکشنبه',
    // عمومی
    'AM'=>'قبل از ظهر','PM'=>'بعد از ظهر','night'=>'شب','Now'=>'اکنون','Today'=>'امروز',
    // وضعیت‌ها
    'clear'=>'صاف','cloudy'=>'ابری','partly cloudy'=>'نیمه‌ابری','overcast'=>'ابری کامل',
    'snow showers'=>'برف پراکنده','light snow'=>'برف سبک','heavy snow'=>'برف سنگین','snow'=>'برف',
    'rain showers'=>'رگبار باران','light rain'=>'باران سبک','heavy rain'=>'باران شدید','rain'=>'باران',
    'drizzle'=>'نم‌نم','sleet'=>'یخ‌باران','fog'=>'مه','thunder'=>'رعدوبرق',
    // برچسب‌ها
    'Outlook'=>'چشم‌انداز','Forecast'=>'پیش‌بینی','Current Weather'=>'هوای فعلی',
    'max'=>'حداکثر','min'=>'حداقل','Temp'=>'دما','Wind'=>'باد','Gust'=>'تندباد',
    'Freezing level'=>'تراز انجماد','Freezing'=>'یخبندان','Sea lvl'=>'سطح دریا',
    // مکان/کشور
    'Airport'=>'فرودگاه','Islamic Rep'=>'جمهوری اسلامی ایران','Iran'=>'ایران',
  ];

  // جهت‌های ۱۶گانه (به‌صورت توکن مستقل)
  $dirs = [
    'N'=>'شمالی','NNE'=>'شمال‌شمال‌شرقی','NE'=>'شمال‌شرقی','ENE'=>'شرق‌شمال‌شرقی',
    'E'=>'شرقی','ESE'=>'شرق‌جنوب‌شرقی','SE'=>'جنوب‌شرقی','SSE'=>'جنوب‌جنوب‌شرقی',
    'S'=>'جنوبی','SSW'=>'جنوب‌جنوب‌غربی','SW'=>'جنوب‌غربی','WSW'=>'غرب‌جنوب‌غربی',
    'W'=>'غربی','WNW'=>'غرب‌شمال‌غربی','NW'=>'شمال‌غربی','NNW'=>'شمال‌شمال‌غربی',
  ];

  // شدت باد
  $intensity = [
    'calm'     => 'آرام (بی‌باد)',
    'light'    => 'سبک',
    'gentle'   => 'ملایم',
    'moderate' => 'متوسط',
    'fresh'    => 'نسبتاً شدید',
    'strong'   => 'شدید',
  ];

  libxml_use_internal_errors(true);
  $doc = new DOMDocument();
  $doc->loadHTML('<?xml encoding="utf-8"?><div id="wrap">'.$html.'</div>');
  $xp = new DOMXPath($doc);

  foreach ($xp->query('//*[@id="wrap"]//text()[normalize-space()]') as $text) {
    $parent = strtolower($text->parentNode->nodeName);
    if (in_array($parent, ['script','style'])) continue;

    $t = $text->nodeValue;
    $t = str_replace(["\xC2\xA0", "\xE2\x80\x8C"], ' ', $t); // NBSP, ZWNJ به فاصله

    foreach ($map as $en=>$fa){
      $t = preg_replace('/\b'.preg_quote($en,'/').'\b/ui', $fa, $t);
    }

    // —— قطعه‌های «هوای فعلی / باد» به‌صورت توکنی ——
    // calm
    $t = preg_replace('/\bcalm\b/i', $intensity['calm'], $t);

    // شدت‌های باد (light/gentle/moderate/fresh/strong) به‌عنوان صفت
    foreach ($intensity as $en=>$fa){
      if ($en==='calm') continue;
      $t = preg_replace('/\b'.preg_quote($en,'/').'\b/i', $fa, $t);
    }

    // winds / wind
    $t = preg_replace('/\bwinds?\b/i', 'باد', $t);
    // breezes
    $t = preg_replace('/\bbreezes?\b/i', 'نسیم', $t);

    // from / from the
    $t = preg_replace('/\bfrom\s+the\b/i', ' از ', $t);
    $t = preg_replace('/\bfrom\b/i', ' از ', $t);

    // with gusts to / gusts to / gusts up to / gusting to
    $t = preg_replace('/\bwith\s+gusts\s+(?:up\s+to|to)\b/i', ' با تندباد تا ', $t);
    $t = preg_replace('/\bgusts?\s+(?:up\s+to|to)\b/i', ' تندباد تا ', $t);
    $t = preg_replace('/\bgusting\s+to\b/i', ' با تندباد تا ', $t);

    // جهت‌ها: هرجا به‌صورت توکن مستقل دیده شد
    $t = preg_replace_callback('/\b(N|NNE|NE|ENE|E|ESE|SE|SSE|S|SSW|SW|WSW|W|WNW|NW|NNW)\b/u',
      function($m) use ($dirs){ return $dirs[$m[1]] ?? $m[1]; }, $t
    );

    // —— خط پایانی «obs from … km away / … m elevation» (نسخهٔ مقاوم) ——
    // اگر نسخهٔ کامل به‌صورت یک‌تکه وجود داشت، همان را بساز:
    $t = preg_replace_callback(
      '/\bobs\.?\s+from\s+([^:]+):\s*([\d.,]+)\s*km\s*away\s*\/\s*([\d.,]+)\s*m(?:eters?)?\s*elevation\b/i',
      function($m){
        $place = preg_replace('/\s*,\s*/u', '، ', $m[1]);
        // چند جایگزینی رایج
        $place = str_replace(['Tehran','Mehrabad'], ['تهران','مهرآباد'], $place);
        $dist  = $m[2];
        $elev  = $m[3];
        return "مشاهدات ایستگاهی از {$place} — در فاصله {$dist} کیلومتری — ارتفاع {$elev} متر";
      }, $t
    );
    // اگر جداجدا افتاده: ترجمهٔ جزءبه‌جزء
    $t = preg_replace('/\bobs\.?\s+from\b/i', 'مشاهدات ایستگاهی از', $t);
    $t = preg_replace('/\baway\b/i', ' کیلومتر فاصله', $t);
    $t = preg_replace('/\belevation\b/i', 'ارتفاع', $t);

    // —— واحدها فقط پس از عدد ——
    $t = preg_replace('/(?<=\d)\s?cm\b/u', ' سانتی‌متر', $t);
    $t = preg_replace('/(?<=\d)\s?mm\b/u', ' میلی‌متر', $t);
    $t = preg_replace('/(?<=\d)\s?in\b/u', ' اینچ',      $t);
    $t = preg_replace('/(?<=\d)\s?ft\b/u', ' فوت',       $t);
    $t = preg_replace('/(?<=\d)\s?m\b/u',  ' متر',       $t);
    $t = preg_replace('/(?<=\d)\s?km\b/u', ' کیلومتر',   $t);
    $t = preg_replace('/(?<=\d)\s?mph\b/ui',' مایل/ساعت', $t);
    $t = preg_replace('/(?<=\d)\s?km\/h\b/ui',' کیلومتر/ساعت', $t);
    $t = preg_replace('/(?<=\d)\s?%\b/u',  ' ٪',         $t);

    // ارقام فارسی
    $t = strtr($t, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);

    $text->nodeValue = trim($t);
  }

  // خروجی
  $wrap = $doc->getElementById('wrap'); $out='';
  foreach ($wrap->childNodes as $c){ $out .= $doc->saveHTML($c); }
  return $out;
}

/* ------------- Fetch & cache feed -------------- */
function sff_get_feed_html($resort='Tochal',$elev='mid',$units='m'){
  $resort = preg_replace('/[^A-Za-z0-9\-]/','',$resort);
  $felev  = sff_norm_elev($elev);                // bottom => bot
  $units  = ($units==='i') ? 'i' : 'm';

  $url = "https://www.snow-forecast.com/resorts/$resort/forecasts/feed/$felev/$units";
  $key = 'sff_feed_'.md5($url.'|'.sff_cache_salt());
  if ($cached = get_transient($key)) return $cached;

  $page = sff_http_get($url);
  if(!$page) return false;

  $feed = sff_extract_feed($page);
  if(!$feed) $feed = $page; // fallback
  $feed = sff_strip_feed_parts($feed); // ← حذف wf-location
  $feed = sff_abs_urls($feed);
  $feed = sff_translate_fa_dom($feed);

  set_transient($key, $feed, HOUR_IN_SECONDS);
  return $feed;
}

/* ---------- Assets (UI سفید، فونت فارسی، ریسپانسیو و وسط‌چین) ---------- */
add_action('wp_enqueue_scripts', function(){
  // CSS رسمی فید
  wp_enqueue_style('sff-feedcss', 'https://www.snow-forecast.com/stylesheets/feed.css', [], null);

  // UI ما
  $css = '
  /* ظرف وسط‌چین */
  .sff-wrap{max-width:1100px;margin:0 auto;padding:12px}

  /* کارت سفید با متن مشکی و فونت فارسی (قابل تغییر با --sff-font) */
  .sff-card{--sff-font:"Vazirmatn","IRANSansX","IRANSans","Shabnam","Tahoma",sans-serif;
            --sff-border:#e5e7eb; --sff-text:#111; --sff-muted:#6b7280;
            direction:rtl;background:#fff;color:var(--sff-text);
            border:1px solid var(--sff-border);border-radius:16px;padding:16px;
            box-shadow:0 8px 24px rgba(17,17,17,.06);font-family:var(--sff-font)}
  .sff-head{display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap;margin-bottom:12px}
  .sff-left{display:flex;align-items:center;gap:10px}
  .sff-label{font-size:14px}
  .sff-select{appearance:none;padding:10px 12px;border:1px solid var(--sff-border);border-radius:12px;background:#fff;min-width:160px}
  .sff-date{font-size:12px;color:var(--sff-muted)}
  .sff-chips{display:flex;gap:6px;flex-wrap:wrap}
  .sff-chip{padding:6px 10px;border:1px solid var(--sff-border);border-radius:999px;background:#fff;color:#111;cursor:pointer;font-size:12px}
  .sff-chip.active{background:#111;color:#fff;border-color:#111}
  .sff-feedwrap{position:relative}
  .sff-skel{height:220px;border-radius:12px;background:linear-gradient(90deg,#f6f7f9 0%,#eceff3 50%,#f6f7f9 100%);background-size:200% 100%;animation:sffShimmer 1.1s infinite}
  @keyframes sffShimmer{from{background-position:200% 0}to{background-position:-200% 0}}
  .sff-feed{overflow-x:auto;-webkit-overflow-scrolling:touch}
  .sff-note{font-size:12px;color:var(--sff-muted);margin-top:8px}
  .sff-stack{margin-top:12px;border-top:1px dashed var(--sff-border);padding-top:12px}
  .sff-stack h4{margin:0 0 8px;font-weight:600}
  @media (max-width:700px){
    .sff-left{width:100%;justify-content:space-between}
    .sff-select{width:100%}
    .sff-feed::after{content:"برای دیدن همهٔ ستون‌ها، افقی اسکرول کنید";display:block;font-size:11px;color:var(--sff-muted);padding-top:6px}
  }';
  wp_register_style('sff-ui', false);
  wp_enqueue_style('sff-ui');
  wp_add_inline_style('sff-ui', $css);
  $icon_css = '
/* آیکن‌های هواشناسی داخل فید */
.sff-card .sff-feed img.weather-icon,
.sff-card .sff-feed .weather-icon{
  border-radius:20px !important;
}

/* اگر weather-icon روی یک ظرف است نه خود img */
.sff-card .sff-feed .weather-icon{ overflow:hidden; }
.sff-card .sff-feed .weather-icon img{ border-radius:inherit; display:block; object-fit:cover; }
';
wp_add_inline_style('sff-ui', $icon_css);

$temps_oneline_css = '
/* Max/Min در یک خط */
.sff-card .sff-feed .sff-temp-oneline td{ white-space:nowrap !important; }
.sff-card .sff-feed .sff-temp-oneline td .sff-sep{ padding:0 6px; opacity:.7; }
/* کمی جا برای ستون برچسب‌ها تا دوخطی نشود */
.sff-card .sff-feed table#wf-table tr th:first-child{ min-width:190px !important; }
';
wp_add_inline_style('sff-ui', $temps_oneline_css);

  // فونت و سایز جدول Snow-Forecast (ایران‌یکان)
  $override_css = '
/* فونت و پایه‌ی جدول */
.sff-card .sff-feed #wf-weatherfeed,
.sff-card .sff-feed table#wf-table,
.sff-card .sff-feed table#wf-table th,
.sff-card .sff-feed table#wf-table td{
  font-family:"IRANYekan","IRANYekanX","IRANYekanWeb","IranYekan","iranyekan",Tahoma,Arial,sans-serif !important;
  font-size:14px !important;
  line-height:1.6 !important;   /* قبلی 4.4 بود؛ زیاد بود */
  color:#333 !important;
}

/* فاصله‌ی عمودی بین ردیف‌ها (gap) */
.sff-card .sff-feed table#wf-table{
  border-collapse:separate !important;
  border-spacing:0 8px !important;   /* فاصله‌ی ردیف‌ها: 8px */
}

/* پدینگ سلول‌ها برای خوانایی بیشتر */
.sff-card .sff-feed table#wf-table th,
.sff-card .sff-feed table#wf-table td{
  padding:12px 14px !important;
  vertical-align:middle !important;
}

/* فاصله بین آیکن‌های هواشناسی/باد */
.sff-card .sff-feed table#wf-table td img{
  margin-inline:6px !important;
}

/* ردیف «هوای فعلی» کمی جدا و خواناتر باشد */
.sff-card .sff-feed table#wf-table tr:last-child td{
  padding-top:14px !important;
  border-top:1px solid #eee !important;
  background:#fbf7ef33; /* خیلی کمرنگ */
}

/* اگر کلاس weather-icon داریم، گردیِ بیشتر */
.sff-card .sff-feed img.weather-icon,
.sff-card .sff-feed .weather-icon{ border-radius:20px !important; }
';
wp_add_inline_style('sff-ui', $override_css);
$nowrap_css = '
/* باکس را کمی عریض‌تر کن */
.sff-wrap{max-width:1280px;}
.sff-card{max-width:1200px;}

/* در جدول اسنوفورکست، متن‌ها یک‌خطه شوند */
.sff-card .sff-feed #wf-weatherfeed,
.sff-card .sff-feed #wf-weatherfeed *{
  white-space:nowrap !important;
  word-break:normal !important;
}

/* عرض ستونِ برچسب‌ها (سمت راست جدول) را بیشتر کن تا دوخطی نشود */
.sff-card .sff-feed table#wf-table tr th:first-child,
.sff-card .sff-feed table#wf-table tr td:first-child{
  min-width:180px !important;   /* اگر خواستی 160–220 تنظیمش کن */
}

/* ردیف «هوای فعلی» هم کمی جادارتر باشد */
.sff-card .sff-feed table#wf-table tr:last-child td:first-child{
  min-width:240px !important;
}

/* فاصله و خوانایی کلی (می‌ماند از قبل) */
.sff-card .sff-feed table#wf-table{
  border-collapse:separate !important;
  border-spacing:0 8px !important;
}
.sff-card .sff-feed table#wf-table th,
.sff-card .sff-feed table#wf-table td{
  padding:12px 14px !important;
  vertical-align:middle !important;
  line-height:1.6 !important;
}

/* در موبایل اجازه‌ی اسکرول افقی بده؛ اندازه‌ها کمی شُل‌تر شوند */
@media (max-width: 768px){
  .sff-card{max-width:100%;}
  .sff-card .sff-feed{overflow-x:auto;}
  .sff-card .sff-feed table#wf-table tr th:first-child,
  .sff-card .sff-feed table#wf-table tr td:first-child{
    min-width:150px !important;
  }
}
';
wp_add_inline_style('sff-ui', $nowrap_css);


$shrink_css = '
/* کارت به اندازهٔ کلندر (desktop) و وسط‌چین */
.sff-wrap{ display:flex; justify-content:center; }
.sff-card{
  width: -moz-fit-content;  /* Firefox */
  width: fit-content;       /* shrink-wrap */
  max-width: 100%;
  margin-inline:auto;
}

/* خود فید را inline-block بکن تا عرض ذاتی جدول نگه داشته شود */
.sff-feed{ display:inline-block; overflow-x:auto; }

/* سربرگ کش نیاید و باعث تمام‌عرض شدن کارت نشود */
.sff-head{ width:auto; justify-content:flex-start; gap:12px }

/* در موبایل تمام‌عرض شود تا ریسپانسیو به‌هم نریزد */
@media (max-width: 768px){
  .sff-wrap{ display:block; }
  .sff-card{ width:100%; }
  .sff-feed{ display:block; }
}
';
wp_add_inline_style('sff-ui', $shrink_css);

  // JS عمومی
  wp_enqueue_script('sff-js', plugins_url('sff.js', __FILE__), ['jquery'], '1.4.1', true);
  wp_localize_script('sff-js', 'SFF', [
    'ajax'  => admin_url('admin-ajax.php'),
    'nonce' => wp_create_nonce('sff_nonce'),
  ]);
});

/* ---------- Shortcode ---------- */
add_shortcode('snow_forecast_fa', function($atts){
  $a = shortcode_atts([
    'items' => 'توچال:Tochal|دیزین:Dizin|دربندسر:Darbandsar',
    'elev'  => 'mid',        // top|mid|bottom (نمایشی)
    'units' => 'm',          // m|i
    'view'  => 'switch'      // switch|stack
  ], $atts, 'snow_forecast_fa');

  $view  = ($a['view']==='stack') ? 'stack' : 'switch';
  $elev  = in_array($a['elev'], ['top','mid','bottom']) ? $a['elev'] : 'mid';
  $units = ($a['units']==='i') ? 'i' : 'm';

  $resorts = [];
  foreach (explode('|', $a['items']) as $chunk){
    $chunk = trim($chunk); if(!$chunk) continue;
    if (strpos($chunk, ':')!==false){ list($label,$slug) = array_map('trim', explode(':',$chunk,2)); }
    else { $label=$chunk; $slug=$chunk; }
    $slug = preg_replace('/[^A-Za-z0-9\-]/','',$slug);
    if(!$slug) continue;
    $resorts[] = ['label'=>$label?:$slug, 'slug'=>$slug];
  }
  if(empty($resorts)) return '<div class="sff-wrap"><p>هیچ پیستی تنظیم نشده است.</p></div>';

  $uid = 'sff_'.wp_generate_password(6,false,false);

  ob_start(); ?>
  <div class="sff-wrap">
    <div class="sff-card" id="<?php echo esc_attr($uid); ?>" data-view="<?php echo esc_attr($view); ?>" data-elev="<?php echo esc_attr($elev); ?>" data-units="<?php echo esc_attr($units); ?>">
      <div class="sff-head">
        <div class="sff-left">
          <span class="sff-label">پیست</span>
          <select class="sff-select">
            <?php foreach($resorts as $r): ?>
              <option value="<?php echo esc_attr($r['slug']); ?>"><?php echo esc_html($r['label']); ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <?php if($view==='switch'): ?>
          <div class="sff-chips">
            <span class="sff-chip <?php echo $elev==='bottom'?'active':''; ?>" data-elev="bottom">کوهپایه</span>
            <span class="sff-chip <?php echo $elev==='mid'?'active':''; ?>" data-elev="mid">بخش میانی</span>
            <span class="sff-chip <?php echo $elev==='top'?'active':''; ?>" data-elev="top">قله کوه</span>
          </div>
        <?php else: ?>
          <div class="sff-date"></div>
        <?php endif; ?>
      </div>

      <?php if($view==='switch'): ?>
        <div class="sff-feedwrap">
          
          <div class="sff-feed" hidden>...</div>
        </div>
      <?php else: ?>
        <div class="sff-stack" data-elev="top">
          <h4>بالایی</h4>
          <div class="sff-feedwrap"><div class="sff-skel"></div><div class="sff-feed" hidden>...</div></div>
        </div>
        <div class="sff-stack" data-elev="mid">
          <h4>میانی</h4>
          <div class="sff-feedwrap"><div class="sff-skel"></div><div class="sff-feed" hidden>...</div></div>
        </div>
        <div class="sff-stack" data-elev="bottom">
          <h4>پایینی</h4>
          <div class="sff-feedwrap"><div class="sff-skel"></div><div class="sff-feed" hidden>...</div></div>
        </div>
      <?php endif; ?>

      <p class="sff-note">منبع داده: <a href="https://www.snow-forecast.com/" target="_blank" rel="noopener nofollow">Snow-Forecast</a></p>
    </div>
  </div>
  <script>
    (function(){
      var el=document.querySelector('#<?php echo esc_js($uid); ?>');
      if(!el) return;
      try{
        var fmt=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{weekday:'long',year:'numeric',month:'long',day:'numeric'});
        var spot = el.querySelector('.sff-date'); if(spot) spot.textContent='امروز: '+fmt.format(new Date());
      }catch(e){}
    })();
  </script>
  <?php
  return ob_get_clean();
});

/* ---------- AJAX ---------- */
add_action('wp_ajax_sff_load','sff_ajax_load');
add_action('wp_ajax_nopriv_sff_load','sff_ajax_load');
function sff_ajax_load(){
  check_ajax_referer('sff_nonce','nonce');
  $slug  = isset($_POST['slug'])  ? preg_replace('/[^A-Za-z0-9\-]/','',$_POST['slug']) : 'Tochal';
  $elev  = isset($_POST['elev']) ? $_POST['elev'] : 'mid'; // آزاد؛ در get_feed نرمال می‌شود
  $units = (isset($_POST['units']) && $_POST['units']==='i') ? 'i' : 'm';
  $html = sff_get_feed_html($slug,$elev,$units);
  if(!$html) wp_send_json_error(['message'=>'خطا در دریافت/پردازش فید.']);
  wp_send_json_success(['html'=>$html]);
}

/* ---------- Front JS ---------- */
add_action('wp_print_footer_scripts', function(){
  if (wp_script_is('sff-js','enqueued')): ?>
<script>
(function($){
  function loadOne($target, slug, elev, units){
  var $wrap = $target.find('.sff-feedwrap').first();
  var $feed = $wrap.find('.sff-feed');

  // قفل ارتفاع فعلی تا باکس نلرزد
  var h = $feed.outerHeight();
  if(!h || h < 160) h = 220;
  $wrap.css('min-height', h + 'px');

  // فقط لودر دیده شود
  $wrap.addClass('loading');

  $.post(SFF.ajax, {action:'sff_load', nonce:SFF.nonce, slug:slug, elev:elev, units:units}, function(res){
    if(res && res.success && res.data && res.data.html){
      $feed.html(res.data.html);
      sffPostProcess($feed);
    }else{
      $feed.html('<span>خطا در دریافت داده.</span>');
    }
    $feed.removeAttr('hidden'); // بار اول هم نمایش بعد از لود
  }, 'json').fail(function(){
    $feed.html('<span>خطای شبکه.</span>');
    $feed.removeAttr('hidden');
  }).always(function(){
    // پایان لود: لودر برداشته شود و قفل ارتفاع آزاد
    $wrap.removeClass('loading');
    $wrap.css('min-height','');
  });
}
  function sffPostProcess($root){
  // 1) حداکثر/حداقل در یک خط (جایگزینی <br>)
  try{
    var $table = $root.find('#wf-table'); if($table.length){
      var $row = $table.find('tr').filter(function(){
        var t = ($(this).find('th,td').first().text()||'').replace(/\s+/g,' ').trim();
        return /حداکثر\s*\/\s*حداقل/i.test(t) || /max\s*\/\s*min/i.test(t);
      });
      if($row.length){
        $row.addClass('sff-temp-oneline');
        $row.find('td br').replaceWith('<span class="sff-sep"> | </span>');
      }
    }
  }catch(e){}

  // 2) «هوای فعلی» اگر هنوز انگلیسی است، روی نودهای متنی فارسی‌سازی شود
  try{
    var dirs = {
      N:'شمالی',NNE:'شمال‌شمال‌شرقی',NE:'شمال‌شرقی',ENE:'شرق‌شمال‌شرقی',
      E:'شرقی',ESE:'شرق‌جنوب‌شرقی',SE:'جنوب‌شرقی',SSE:'جنوب‌جنوب‌شرقی',
      S:'جنوبی',SSW:'جنوب‌جنوب‌غربی',SW:'جنوب‌غربی',WSW:'غرب‌جنوب‌غربی',
      W:'غربی',WNW:'غرب‌شمال‌غربی',NW:'شمال‌غربی',NNW:'شمال‌شمال‌غربی'
    };
    var reDir = /\b(N|NNE|NE|ENE|E|ESE|SE|SSE|S|SSW|SW|WSW|W|WNW|NW|NNW)\b/g;

    $root.find('#wf-weatherfeed *').contents().each(function(){
      if(this.nodeType!==3) return; // فقط متن
      var t = this.nodeValue;
      if(!t || !/[A-Za-z]/.test(t)) return;

      // نرمال‌سازی فاصله‌های خاص
      t = t.replace(/\u00A0|\u200C/g,' ');

      // شدت باد و اجزای رایج «هوای فعلی»
      t = t.replace(/\bbreezes?\b/gi,'نسیم')
           .replace(/\bwinds?\b/gi,'باد')
           .replace(/\bcalm\b/gi,'آرام (بی‌باد)')
           .replace(/\blight\b/gi,'سبک')
           .replace(/\bgentle\b/gi,'ملایم')
           .replace(/\bmoderate\b/gi,'متوسط')
           .replace(/\bfresh\b/gi,'نسبتاً شدید')
           .replace(/\bstrong\b/gi,'شدید')
           .replace(/\bfrom\s+the\b/gi,' از ')
           .replace(/\bfrom\b/gi,' از ')
           .replace(/\bwith\s+gusts\s+(?:up\s+to|to)\b/gi,' با تندباد تا ')
           .replace(/\bgusts?\s+(?:up\s+to|to)\b/gi,' تندباد تا ')
           .replace(/\bgusting\s+to\b/gi,' با تندباد تا ')
           .replace(/\bCurrent Weather\b/gi,'هوای فعلی');

      // جهت‌ها
      t = t.replace(reDir, (m)=>dirs[m]||m);

      // ایران/فرودگاه/… در خط پایانی
      t = t.replace(/\bAirport\b/gi,'فرودگاه')
           .replace(/\bIslamic Rep\b/gi,'جمهوری اسلامی ایران')
           .replace(/\bIran\b/gi,'ایران')
           .replace(/\bobs\.?\s+from\b/gi,'مشاهدات ایستگاهی از')
           .replace(/\baway\b/gi,' کیلومتر فاصله')
           .replace(/\belevation\b/gi,'ارتفاع');

      // واحدها پس از عدد
      t = t.replace(/(?<=\d)\s?km\/h\b/gi,' کیلومتر/ساعت')
           .replace(/(?<=\d)\s?mph\b/gi,' مایل/ساعت')
           .replace(/(?<=\d)\s?km\b/gi,' کیلومتر')
           .replace(/(?<=\d)\s?m\b/gi,' متر')
           .replace(/(?<=\d)\s?%\b/g,' ٪');

      // ارقام فارسی
      t = t.replace(/\d/g, d => '۰۱۲۳۴۵۶۷۸۹'[d]);

      this.nodeValue = t;
    });
  }catch(e){}
}


  function loadCard($card){
    var slug  = $card.find('.sff-select').val();
    var units = $card.attr('data-units');
    var view  = $card.attr('data-view');

    if(view==='stack'){
      $card.find('.sff-stack').each(function(){
        var elev = $(this).attr('data-elev');      // top | mid | bottom
        loadOne($(this), slug, elev, units);
      });
    } else {
      var elev = $card.attr('data-elev');          // top | mid | bottom
      loadOne($card, slug, elev, units);
    }
  }

  // تغییر پیست
  $(document).on('change', '.sff-card .sff-select', function(){
    loadCard($(this).closest('.sff-card'));
  });

  // تغییر ارتفاع در حالت switch
  $(document).on('click', '.sff-card .sff-chip', function(){
    var $chip=$(this), $card=$chip.closest('.sff-card');
    if($card.attr('data-view')!=='switch') return;
    $card.attr('data-elev', $chip.data('elev'));
    $chip.siblings().removeClass('active'); $chip.addClass('active');
    loadCard($card);
  });

  // شروع
  $(function(){ $('.sff-card').each(function(){ loadCard($(this)); }); });
})(jQuery);
</script>
<?php endif; });
