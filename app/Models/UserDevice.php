<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * نموذج جهاز المستخدم — المصدر الوحيد لبيانات الأجهزة (قرار المستخدم)
 * User device model — the single source of truth for device data.
 *
 * يجمع توكن البايومتري (`DEVICE_TOKEN` — عقد ثابت sha256 لا يتغير) وتوكن الإشعارات
 * الفورية (`FCM_TOKEN`) في جدول واحد `APP_USER_DEVICES`، بعد ترحيلهما من `APP_USERS`
 * (التعطيل الناعم: أعمدة APP_USERS القديمة لم تُحذف بعد لكن الكود لم يكتب عليها).
 * Biometric token and the push FCM token now live together in APP_USER_DEVICES,
 * migrated from APP_USERS (soft-disable: legacy columns stay but receive no writes).
 *
 * الفهرس الفريد `(USER_ID, DEVICE_TOKEN)` يسمح بأجهزة متعددة للمستخدم الواحد (قرار Q3)،
 * والفهرس الدالّي على `FCM_TOKEN` يمنع توكن إشعارات واحداً على جهازين.
 * The (USER_ID, DEVICE_TOKEN) unique key allows several devices per user (Q3), and the
 * function-based index on FCM_TOKEN forbids one push token living on two device rows.
 */
class UserDevice extends Model
{
    protected $connection = 'oracle';

    protected $table = 'APP_USER_DEVICES';

    protected $primaryKey = 'device_id';

    public $timestamps = false;

    protected $fillable = [
        'USER_ID',
        'DEVICE_TOKEN',
        'DEVICE_NAME',
        'PLATFORM',
        'FCM_TOKEN',
        'IS_ACTIVATED',
        'BIOMETRIC_ENABLED',
        'BIOMETRIC_REGISTERED_AT',
        'BIOMETRIC_LAST_USED',
        'NOTIF_ENABLED',
        'LAST_SEEN_AT',
        'NOTE',
        'CREATED_ON',
    ];

    protected $hidden = [
        'DEVICE_TOKEN',
        'device_token',
        'FCM_TOKEN',
        'fcm_token',
    ];

    protected function casts(): array
    {
        return [
            'device_id' => 'integer',
            'user_id' => 'integer',
            'is_activated' => 'integer',
            'biometric_enabled' => 'integer',
            'notif_enabled' => 'integer',
        ];
    }

    /**
     * هل الجهاز نشط للبايومتري؟ (أوراكل قد يعيد اسم العمود بأي حالة)
     * Is the device active for biometric sign-in? Oracle column case is unreliable.
     */
    public function isBiometricActive(): bool
    {
        return (int) ($this->getAttribute('biometric_enabled') ?? $this->getAttribute('BIOMETRIC_ENABLED') ?? 0) === 1
            && (int) ($this->getAttribute('is_activated') ?? $this->getAttribute('IS_ACTIVATED') ?? 0) === 1;
    }
}
