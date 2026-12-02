<?php
if (!defined('CAPTCHA_DEMO_INTERNAL')) { http_response_code(404); exit; }
return ['secret' => getenv('LCHAT_CAPTCHA_SECRET') ?: 'PUT_YOUR_CAPTCHA_SECRET_HERE'];
