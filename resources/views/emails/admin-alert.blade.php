<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 12px;background-color:#edf2f7;">
    @php $font = 'font-family:Helvetica,Arial,sans-serif;'; @endphp
    <center>
        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;max-width:560px;background-color:#ffffff;border-radius:24px;overflow:hidden;">
            <tbody>
                <tr>
                    <td align="center" style="background:#b91c1c;padding:24px;">
                        <span style="font-size:13px;{{ $font }}font-weight:700;color:#fecaca;text-transform:uppercase;letter-spacing:0.08em;display:block;">Filipino Homes alert</span>
                        <span style="font-size:22px;line-height:30px;{{ $font }}font-weight:700;color:#ffffff;display:block;margin-top:6px;">{{ $title }}</span>
                    </td>
                </tr>
                <tr>
                    <td align="left" style="padding:24px 28px 8px;">
                        <span style="font-size:15px;line-height:24px;{{ $font }}color:#344054;display:block;">{{ $detail }}</span>
                    </td>
                </tr>
                <tr>
                    <td align="left" style="padding:8px 28px 28px;">
                        <a href="{{ $link }}" style="display:inline-block;background:#245ee0;color:#ffffff;{{ $font }}font-size:14px;font-weight:700;text-decoration:none;padding:10px 18px;border-radius:10px;">Open System Settings</a>
                        <span style="font-size:12px;line-height:18px;{{ $font }}color:#98a2b3;display:block;margin-top:16px;">You get this because you are an admin and urgent alerts are on in System Settings. The same problem is not mailed again for six hours.</span>
                    </td>
                </tr>
            </tbody>
        </table>
    </center>
</body>
</html>
