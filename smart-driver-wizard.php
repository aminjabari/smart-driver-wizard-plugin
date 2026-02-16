<?php
/**
 * Plugin Name: Smart Driver Wizard
 * Description: سیستم هوشمند ارزیابی رانندگان با React و REST API
 * Version: 1.2.0
 * Author: Amin Jabari
 */

if (!defined('ABSPATH')) exit;

require_once plugin_dir_path(__FILE__) . 'Sadar_Assessment_Plugin.php';

$sadar_plugin = new Sadar_Assessment_Plugin();

// ثبت هوک فعال‌سازی در فایل اصلی با اشاره به متد داخل کلاس
register_activation_hook(__FILE__, [$sadar_plugin, 'create_table']);

/**
 * ثبت اسکریپت‌ها در سیستم وردپرس
 */
add_action('wp_enqueue_scripts', function() {
    $dist_path = plugin_dir_path(__FILE__) . 'dist/';
    $dist_url  = plugin_dir_url(__FILE__) . 'dist/';
    $manifest_path = $dist_path . '.vite/manifest.json';

    if (!file_exists($manifest_path)) return;

    $manifest = json_decode(file_get_contents($manifest_path), true);

    // دریافت نام فایل‌های تولید شده توسط Vite
    $main_js = $manifest['index.html']['file'] ?? '';
    $main_css = $manifest['index.html']['css'][0] ?? '';

    // ثبت فایل اصلی React
    wp_register_script('sdw-react-app', $dist_url . $main_js, array(), null, true);
    wp_register_style('sdw-react-styles', $dist_url . $main_css, array(), null);

    // ثبت اسکریپت پل ارتباطی (JS)
    $js_file_path = plugin_dir_path(__FILE__) . 'assets/js/sdw-events-bridge.js';
    wp_register_script(
        'sdw-events-bridge',
        plugins_url('assets/js/sdw-events-bridge.js', __FILE__),
        array(),
        file_exists($js_file_path) ? filemtime($js_file_path) : '1.0.0',
        true
    );

    // ثبت استایل (CSS)
    $css_file_path = plugin_dir_path(__FILE__) . 'assets/css/sdw.css';
    wp_register_style(
        'sdw-main-style',
        plugins_url('assets/css/sdw.css', __FILE__),
        array(),
        file_exists($css_file_path) ? filemtime($css_file_path) : '1.0.0'
    );



    // دریافت اطلاعات کاربر لاگین شده
    $user_data = array(
        'isLoggedIn' => is_user_logged_in(),
        'user'       => null
    );

    if (is_user_logged_in()) {
        $current_user = wp_get_current_user();
        // فرض بر این است که شماره موبایل در متا 'phone' ذخیره شده است
        $phone = get_user_meta($current_user->ID, 'phone', true);

        $user_data['user'] = array(
            'username' => esc_js($current_user->display_name),
            'phone'    => esc_js($phone),
            'email'    => esc_js($current_user->user_email)
        );
    }

    // ارسال تنظیمات به فایل پل ارتباطی (Bridge)
    wp_localize_script('sdw-events-bridge', 'wpUser', array(
        'root'  => esc_url_raw(rest_url()),
        'nonce' => wp_create_nonce('wp_rest'),
        'auth'  => $user_data // اطلاعات لاگین در اینجا قرار می‌گیرد
    ));


});

/**
 * اجرای شورت‌کد
 */
add_shortcode('driver_wizard', function() {
    wp_enqueue_script('sdw-react-app');
    wp_enqueue_style('sdw-react-styles');
    wp_enqueue_script('sdw-events-bridge');
//    wp_enqueue_style('sdw-main-style');

    return '<div id="root"></div>';
});

/**
 * سازگاری با ماژول‌های Vite
 */
add_filter('script_loader_tag', function($tag, $handle, $src) {
    if ('sdw-react-app' !== $handle) return $tag;
    return '<script type="module" src="' . esc_url($src) . '"></script>';
}, 10, 3);

/**
 * ثبت مسیر REST API اختصاصی برای دریافت رویدادها
 */
add_action('rest_api_init', function () {
    register_rest_route('sdw/v1', '/events', array(
        'methods'             => 'POST',
        'callback'            => 'sdw_handle_rest_event',
        'permission_callback' => '__return_true', // اجازه به همه (امنیت توسط نانس چک می‌شود)
    ));
});

/**
 * پردازشگر رویدادها
 */
function sdw_handle_rest_event($request) {
    $data = $request->get_json_params();

    if (empty($data)) {
        return new WP_REST_Response(['message' => 'No data received'], 400);
    }

    $action_type = sanitize_text_field($data['action'] ?? '');

    // استخراج اطلاعات اصلی

    $user_info   = $data['userInfo'] ?? [];
    $answers     = $data['assessmentAnswers'] ?? [];
    $is_eligible = $data['isEligible'] ?? null;
    $current_step = intval($data['currentStep'] ?? 0);

    // استخراج جزئیات کاربر
    $full_name    = sanitize_text_field($user_info['fullName'] ?? '');
    $phone_number = sanitize_text_field($user_info['phoneNumber'] ?? '');
    $province     = sanitize_text_field($user_info['province'] ?? '');

    switch ($action_type) {
        case 'assessment_completed':
          //عضویت در ورکفلوی مراحل
            if ( class_exists( '\SmsWorkflow\SMS_Workflow_Runner' ) ) {
                $runner = \SmsWorkflow\SMS_Workflow_Runner::get_instance();
                $workflow_name='نام ورکفلو';

                $user_info = [
                    'name'  => $full_name, // مقدار جایگزین [user_name]
                    'phone' => $phone_number // مقدار جایگزین [user_phone]
                ];

                $runner->add_user_to_workflow_by_name($workflow_name, $user_info, $phone_number);
            } else {
                // در صورتی که کلاس پیدا نشد، خطایی در لاگ ثبت می‌شود
                error_log( 'SMS Marketing Workflow Error: SMS_Workflow_Runner class not found.' );
            }
            break;

        case 'welcome_started':
        //عضویت در ورکفلوی مراحل
        break;

        case 'registration_clicked':
            if(class_exists( '\SmsWorkflow\SMS_Workflow_Runner' )) {
                $workflow_runner
                    = \SmsWorkflow\SMS_Workflow_Runner::get_instance();
                $workflow_runner->add_user_to_workflow_by_name(
                    'کلیک ثبت نام ویزارد',
                    ['name' => $full_name, 'phone' => $phone_number, 'province'=>$province],
                    $phone_number
                );
            }
            break;

        default:
            break;
    }

    // در اینجا می‌توانید داده‌ها را پردازش یا ذخیره کنید
    // مثال: error_log("Action: " . $action_type);

    return new WP_REST_Response([
        'status' => 'success',
        'received_action' => $action_type
    ], 200);
}