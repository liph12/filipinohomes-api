<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body style="margin:0;padding:32px 12px;background-color:#edf2f7;">
    @php
        $font = 'font-family:Helvetica,Arial,sans-serif;';
        $kindLabel = ['new' => 'New', 'improved' => 'Improved', 'fixed' => 'Fixed', 'technical' => 'Behind the scenes'];
        $kindColor = ['new' => '#1d4fc4', 'improved' => '#15803d', 'fixed' => '#b45309', 'technical' => '#667085'];
    @endphp
    <center>
        <table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;margin:0;padding:0;">
            <tbody>
                <tr>
                    <td align="center" valign="top" style="margin:0;padding:0;">
                        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;max-width:600px;background-color:#ffffff;border-radius:24px;overflow:hidden;">
                            <tbody>
                                <tr>
                                    <td align="center" valign="top" style="background:#245ee0;padding:32px 24px 24px;">
                                        <img align="center" alt="Filipino Homes" src="https://api2.filipinohomes.com/fh-logo-white.png" width="280" style="max-width:280px;width:100%;display:inline !important;border:0;height:auto;" />
                                    </td>
                                </tr>
                                <tr>
                                    <td align="left" valign="top" style="padding:28px 24px 8px;">
                                        <span style="font-size:22px;line-height:30px;{{ $font }}font-weight:700;color:#162033;display:block;">What's new, {{ $monthLabel }}</span>
                                        <span style="font-size:15px;line-height:22px;{{ $font }}color:#475467;display:block;margin-top:8px;">Hi {{ $firstName }}, here {{ count($entries) === 1 ? 'is the update' : 'are the updates' }} you have not opened yet.</span>
                                    </td>
                                </tr>
                                @foreach ($entries as $entry)
                                <tr>
                                    <td align="left" valign="top" style="padding:14px 24px 0;">
                                        <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;border:1px solid #d6dee8;border-radius:12px;">
                                            <tr>
                                                <td style="padding:14px 16px;">
                                                    <span style="font-size:12px;{{ $font }}font-weight:700;color:{{ $kindColor[$entry['kind']] ?? '#667085' }};text-transform:uppercase;letter-spacing:0.06em;display:block;">{{ $kindLabel[$entry['kind']] ?? 'Update' }}</span>
                                                    <span style="font-size:17px;line-height:24px;{{ $font }}font-weight:700;color:#162033;display:block;margin-top:4px;">{{ $entry['title'] }}</span>
                                                    <span style="font-size:14px;line-height:21px;{{ $font }}color:#344054;display:block;margin-top:6px;">{{ $entry['summary'] }}</span>
                                                    @if (! empty($entry['where_to_find']))
                                                        <span style="font-size:13px;line-height:19px;{{ $font }}color:#667085;display:block;margin-top:6px;">Where: {{ $entry['where_to_find'] }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                                @endforeach
                                <tr>
                                    <td align="center" valign="top" style="padding:26px 24px 10px;">
                                        <a href="{{ $url }}" style="display:inline-block;background:#245ee0;color:#ffffff;{{ $font }}font-size:15px;font-weight:700;text-decoration:none;padding:13px 28px;border-radius:10px;">See what's new</a>
                                    </td>
                                </tr>
                                <tr>
                                    <td align="left" valign="top" style="padding:14px 24px 28px;">
                                        <span style="font-size:12px;line-height:18px;{{ $font }}color:#98a2b3;display:block;">Sent once a month to agents with something they have not opened yet. Open an update on the page and it stops being listed.</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </td>
                </tr>
            </tbody>
        </table>
    </center>
</body>
</html>
