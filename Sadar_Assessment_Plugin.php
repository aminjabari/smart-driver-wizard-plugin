<?php

class Sadar_Assessment_Plugin {

    private $table_name;
    private $allowed_origins = [
        'https://id-preview--7c1751a5-b32c-46df-acd0-5e15d39ef7f9.lovable.app',
        'https://7c1751a5-b32c-46df-acd0-5e15d39ef7f9.lovableproject.com',
        'http://localhost:5173',
        'https://preview--drive-licence-wizard.lovable.app'
    ];

    public function __construct() {
//        error_log('initial');
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'user_assessments';

        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('rest_api_init', [$this, 'setup_cors']);
    }
    /**
     * تنظیم CORS به روش استاندارد وردپرس
     */
    public function setup_cors() {
        // حذف فیلتر قبلی اگر وجود داشت
        remove_filter('rest_pre_serve_request', 'rest_send_cors_headers');

        // استفاده از فیلترهای داخلی وردپرس برای مدیریت دقیق Origin
        add_filter('allowed_http_origins', [$this, 'add_allowed_origins']);

        // ارسال هدرهای اضافی مثل Credentials و Methods
        add_action('rest_api_init', function() {
            header("Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS");
            header("Access-Control-Allow-Credentials: true");
            header("Access-Control-Allow-Headers: Content-Type, Authorization, X-WP-Nonce");
        }, 15);
    }

    /**
     * اضافه کردن دامنه‌های شما به لیست سفید وردپرس
     */
    public function add_allowed_origins($origins) {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';

        // اگر Origin در لیست ما بود، آن را به لیست سفید وردپرس اضافه کن
        if (in_array($origin, $this->allowed_origins)) {
            $origins[] = $origin;
        }
        // برای حالت Debug
        elseif (defined('WP_DEBUG') && WP_DEBUG) {
            $origins[] = $origin;
        }

        return $origins;
    }




    /**
     * ایجاد جدول دیتابیس
     */
    public function create_table() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
//        error_log('table');

        $sql = "CREATE TABLE IF NOT EXISTS {$this->table_name} (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(255) NOT NULL,
            phone_number VARCHAR(20) NOT NULL,
            province VARCHAR(100) NULL,
            is_eligible TINYINT(1) DEFAULT 0,
            assessment_answers LONGTEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_phone (phone_number)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);


        $table_tags = $wpdb->prefix . 'phone_tags'; // جدول جدید
        // جدول جدید برای تگ‌های مبتنی بر شماره موبایل
        $sql_tags = "CREATE TABLE " . $table_tags . " (
        id BIGINT(20) NOT NULL AUTO_INCREMENT,
        phone VARCHAR(20) NOT NULL,
        tag_name VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY phone_idx (phone),
        UNIQUE KEY phone_tag_idx (phone, tag_name) 
    ) " . $charset_collate . ";";

        dbDelta( $sql_tags );
//        error_log('table last');

    }

    /**
     * ثبت REST API Routes
     */
    public function register_routes() {
        $namespace = 'sadar/v1';

        // Handle OPTIONS preflight
        register_rest_route($namespace, '/assessments', [
            'methods'  => 'OPTIONS',
            'callback' => function() {
                return new WP_REST_Response(null, 204);
            },
            'permission_callback' => '__return_true'
        ]);

        register_rest_route($namespace, '/assessments/(?P<id>\d+)', [
            'methods'  => 'OPTIONS',
            'callback' => function() {
                return new WP_REST_Response(null, 204);
            },
            'permission_callback' => '__return_true'
        ]);

        // GET assessment
        register_rest_route($namespace, '/assessments', [
            [
                'methods'  => 'GET',
                'callback' => [$this, 'get_assessment'],
                'permission_callback' => '__return_true',
                'args' => [
                    'phone_number' => [
                        'required' => true,
                        'type' => 'string',
                        'sanitize_callback' => 'sanitize_text_field'
                    ]
                ]
            ],
            [
                'methods'  => 'POST',
                'callback' => [$this, 'save_assessment'], // تغییر به upsert
                'permission_callback' => '__return_true'
            ]
        ]);

        // PUT assessment
        register_rest_route($namespace, '/assessments/(?P<id>\d+)', [
            'methods'  => 'PUT',
            'callback' => [$this, 'update_assessment'],
            'permission_callback' => '__return_true',
            'args' => [
                'id' => [
                    'required' => true,
                    'type' => 'integer'
                ]
            ]
        ]);
    }

    /**
     * دریافت ارزیابی با شماره تلفن
     */
    public function get_assessment($request) {
        global $wpdb;

        $phone = $request->get_param('phone_number');

        $result = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$this->table_name} WHERE phone_number = %s ORDER BY created_at DESC LIMIT 1",
                $phone
            ),
            ARRAY_A
        );

        if (!$result) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Assessment not found'
            ], 404);
        }

        return $this->format_response($result);
    }

    /**
     * ذخیره یا به‌روزرسانی ارزیابی (Upsert)
     */
    public function save_assessment($request) {
        global $wpdb;
        $evaluated_tag='Evaluated';
        $approved_tag='Approved-140411';

        $params = $request->get_json_params();

        // Validation
        if (empty($params['full_name']) || empty($params['phone_number'])) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'full_name and phone_number are required'
            ], 400);
        }

        $phone = sanitize_text_field($params['phone_number']);
        $province=sanitize_text_field($params['province']);
        $full_name=sanitize_text_field($params['full_name']);
        $phone=$this->clean_phone($phone);

        // چک کردن وجود رکورد قبلی
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id FROM {$this->table_name} WHERE phone_number = %s LIMIT 1",
                $phone
            )
        );

        $data = [
            'full_name' => $full_name,
            'phone_number' => $phone,
            'province' => $province,
            'is_eligible' => isset($params['is_eligible']) ? (int)(bool)$params['is_eligible'] : 0,
            'assessment_answers' => isset($params['assessment_answers']) ? wp_json_encode($params['assessment_answers']) : null
        ];



        if ($existing) {
            // Update
            $wpdb->update($this->table_name, $data, ['id' => $existing->id]);
            $id = $existing->id;
            $status = 200;
        } else {
            // Insert
            $wpdb->insert($this->table_name, $data);
            $id     = $wpdb->insert_id;
            $status = 201;


        }

        $this->add_tag_to_phone($phone, $evaluated_tag);
        if ($this->is_approved_province($province))
        {
            $this->add_tag_to_phone( $phone,  $approved_tag);
            if(!$this->phone_has_tag($phone,'Registered'))
            {
                if(class_exists( '\SmsWorkflow\SMS_Workflow_Runner' )) {
                    $workflow_runner
                        = \SmsWorkflow\SMS_Workflow_Runner::get_instance();
                    $workflow_runner->add_user_to_workflow_by_name(
                        'پرورش مشتریان ثبت نام کارت هوشمند رانندگی',
                        ['name' => $full_name, 'phone' => $phone, 'province'=>$province],
                        $phone
                    );
                }
            }
        }

        if (!$id) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Failed to save assessment'
            ], 500);
        }

        $record = $wpdb->get_row("SELECT * FROM {$this->table_name} WHERE id = $id", ARRAY_A);
        return $this->format_response($record, $status);


    }

    /**
     * به‌روزرسانی ارزیابی با ID
     */
    public function update_assessment($request) {
        global $wpdb;

        $id = (int) $request->get_param('id');
        $params = $request->get_json_params();

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->table_name} WHERE id = %d",
            $id
        ));

        if (!$exists) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'Assessment not found'
            ], 404);
        }

        $data = [];

        if (isset($params['full_name'])) {
            $data['full_name'] = sanitize_text_field($params['full_name']);
        }
        if (isset($params['province'])) {
            $data['province'] = sanitize_text_field($params['province']);
        }
        if (isset($params['is_eligible'])) {
            $data['is_eligible'] = (int)(bool)$params['is_eligible'];
        }
        if (isset($params['assessment_answers'])) {
            $data['assessment_answers'] = wp_json_encode($params['assessment_answers']);
        }

        if (!empty($data)) {
            $wpdb->update($this->table_name, $data, ['id' => $id]);
        }

        $record = $wpdb->get_row("SELECT * FROM {$this->table_name} WHERE id = $id", ARRAY_A);
        return $this->format_response($record);
    }

    /**
     * فرمت‌دهی response
     */
    private function format_response($record, $status = 200) {
        $record['assessment_answers'] = json_decode($record['assessment_answers'], true);
        $record['is_eligible'] = (bool) $record['is_eligible'];
        $record['id'] = (int) $record['id'];

        return new WP_REST_Response([
            'success' => true,
            'data' => $record
        ], $status);
    }

    /**
     * متد کمکی برای پاکسازی شماره موبایل (بر اساس منطق استاندارد شما)
     */
    private function clean_phone(string $phone): string {
        // حذف هر کاراکتری که عدد نیست
        $phone = preg_replace('/[^0-9]/', '', $phone);

        // اگر شماره با 98 شروع شده باشد، آن را حذف می‌کنیم
        if (substr($phone, 0, 2) === '98') {
            $phone = substr($phone, 2);
        }

        // اطمینان از اینکه شماره حتماً با صفر شروع می‌شود
        if (substr($phone, 0, 1) !== '0') {
            $phone = '0' . $phone;
        }

        return $phone;
    }

    /**
     * افزودن تگ به یک شماره موبایل
     */
    public function add_tag_to_phone(string $phone, string $tag_name) {
        global $wpdb;
        $phone = $this->clean_phone($phone);
        $table_name = $wpdb->prefix . 'phone_tags';

        // استفاده از INSERT IGNORE یا REPLACE (به دلیل وجود UNIQUE KEY)
        $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $table_name (phone, tag_name) VALUES (%s, %s)",
            $phone, $tag_name
        ));

    }

    /**
     * دریافت تمامی تگ‌های یک شماره موبایل
     */
    public function get_tags_by_phone(string $phone): array {
        global $wpdb;
        $phone = $this->clean_phone($phone);
        $table_name = $wpdb->prefix . 'phone_tags';

        $results = $wpdb->get_col($wpdb->prepare(
            "SELECT tag_name FROM $table_name WHERE phone = %s",
            $phone
        ));

        return $results ?: [];
    }

    /**
     * بررسی اینکه آیا یک شماره تگ خاصی دارد یا خیر
     */
    public function phone_has_tag(string $phone, string $tag_name): bool {
        global $wpdb;
        $phone = $this->clean_phone($phone);
        $table_name = $wpdb->prefix . 'phone_tags';

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table_name WHERE phone = %s AND tag_name = %s",
            $phone, $tag_name
        ));

        return (bool) $exists;
    }


    /**
     * دریافت لیست استان‌های ایران با قابلیت فیلتر
     *
     * * @return array لیست نام استان‌ها
     */
    public static function get_approved_provinces() {
        $provinces = array(
            'اصفهان', 'البرز',
            'تهران',
            'خراسان رضوی', 'خراسان شمالی', 'زنجان',
            'فارس',  'قم',
            'کرمان', 'کرمانشاه',
            'مازندران', 'مرکزی', 'هرمزگان', 'همدان',
        );

        /**
         * فیلتر برای اصلاح یا افزودن استان‌ها
         *
         */
        return apply_filters('sadar_hooshmand_approved_provinces', $provinces);
    }

    /**
     * بررسی موجود بودن یک نام در لیست استان‌ها
     *
     * * @param string $input_string رشته ورودی برای مقایسه
     * @return bool
     */
    public function is_approved_province($input_string) {
        if (empty($input_string)) {
            return false;
        }

        $provinces = self::get_approved_provinces();

        // پاکسازی فاصله های اضافی برای مقایسه دقیق‌تر
        $trimmed_input = trim($input_string);

        // بررسی وجود مقدار در آرایه
        $is_approved_province = in_array($trimmed_input, $provinces);

        return $is_approved_province;
    }
}


