<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تنبيه طلبات عالقة قبل نقطة البيع</title>
</head>
<body style="margin: 0; padding: 24px; background-color: #f4f4f5; font-family: Tahoma, Arial, sans-serif; color: #18181b; direction: rtl; text-align: right;">
    <div style="max-width: 900px; margin: 0 auto; background-color: #ffffff; border: 1px solid #e4e4e7; border-radius: 8px; padding: 24px;">
        <h1 style="margin: 0 0 12px 0; font-size: 20px; color: #991b1b;">
            تنبيه: {{ $totalCount }} طلب لم يصل إلى نقطة البيع منذ أكثر من {{ $thresholdMinutes }} دقيقة
        </h1>

        <p style="margin: 0 0 20px 0; font-size: 14px; line-height: 1.6; color: #3f3f46;">
            الطلبات التالية مسجلة على المتجر الإلكتروني ولم يُستكمل إرسالها إلى نقطة البيع في الفرع حتى الآن:
        </p>

        @foreach ($groups as $group)
            <div style="margin-bottom: 24px;">
                <h2 style="margin: 0 0 10px 0; font-size: 16px; color: #18181b; border-bottom: 2px solid #e4e4e7; padding-bottom: 6px;">
                    المتجر: {{ $group['domain'] }}
                    <span style="font-weight: normal; font-size: 13px; color: #71717a;">({{ $group['tenant_id'] }})</span>
                </h2>

                <table cellpadding="0" cellspacing="0" border="0" style="width: 100%; border-collapse: collapse; font-size: 13px; text-align: right;">
                    <thead>
                        <tr style="background-color: #f4f4f5;">
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">رقم الطلب</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">الفرع</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">العميل</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">الإجمالي</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">منذ (دقيقة)</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">حالة الإرسال</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">آخر خطأ</th>
                            <th style="padding: 8px 10px; border: 1px solid #e4e4e7;">رابط الطلب</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($group['orders'] as $order)
                            <tr>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7; font-weight: bold; white-space: nowrap;">
                                    {{ $order['order_number'] }}
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7;">
                                    {{ $order['branch_name'] }}
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7;">
                                    <div>{{ $order['customer_name'] }}</div>
                                    @if ($order['customer_phone'])
                                        <div style="color: #52525b; font-size: 12px; direction: ltr; text-align: right;">{{ $order['customer_phone'] }}</div>
                                    @endif
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7; white-space: nowrap;">
                                    {{ number_format($order['total'], 2) }}
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7; white-space: nowrap;">
                                    {{ $order['minutes_waiting'] }}
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7;">
                                    {{ $order['pos_status_label'] }}
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7; color: #991b1b;">
                                    {{ $order['last_error'] ?: '—' }}
                                </td>
                                <td style="padding: 8px 10px; border: 1px solid #e4e4e7; white-space: nowrap;">
                                    @if ($order['admin_url'])
                                        <a href="{{ $order['admin_url'] }}" style="color: #2563eb; text-decoration: none; font-weight: bold;">فتح الطلب</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach

        <p style="margin: 20px 0 0 0; padding-top: 16px; border-top: 1px solid #e4e4e7; font-size: 13px; line-height: 1.6; color: #52525b;">
            لن يصلك تنبيه آخر عن هذه الطلبات. يعيد النظام المحاولة تلقائيًا لمدة 24 ساعة، ويمكنك إعادة الإرسال يدويًا من صفحة الطلب.
        </p>
    </div>
</body>
</html>
