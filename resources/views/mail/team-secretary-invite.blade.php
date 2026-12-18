<div dir="ltr" style="margin:0;padding:32px 16px;background-color:#edf2f7;">
    <center>
        <table align="center" border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;margin:0;padding:0;">
            <tbody>
                <tr>
                    <td align="center" valign="top" style="margin:0;padding:0;">
                        <table border="0" cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;width:100%;max-width:640px;background-color:#ffffff;border-radius:24px;overflow:hidden;box-shadow:0 18px 48px rgba(15, 23, 42, 0.12);">
                            <tbody>
                                <tr>
                                    <td align="center" valign="top" style="background:#245ee0;padding:44px 32px 36px;border-bottom:1px solid #1f478b;">
                                        <img align="center" alt="Filipino Homes" src="https://api2.filipinohomes.com/fh-logo-white.png"
                                            width="350" style="max-width:350px;width:100%;padding-bottom:0;display:inline !important;vertical-align:bottom;border:0;height:auto;outline:none;text-decoration:none;" />
                                    </td>
                                </tr>
                                <tr>
                                    <td align="center" valign="top" style="background-color:#ffffff;padding:40px 32px 20px;">
                                        <span style="font-size:28px;line-height:36px;font-family:Helvetica,Arial,sans-serif;font-weight:700;color:#162033;display:block;">You have been invited to join {{ $teamName }}
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td align="left" valign="top" style="background-color:#ffffff;padding:0 40px 28px;">
                                        <span style="font-size:16px;line-height:28px;font-family:Helvetica,Arial,sans-serif;color:#475467;display:block;">Hello {{ $name }},
                                            <br /><br />
                                            {{ $inviterName }} added you as a secretary of {{ $teamName }} on Filipino Homes. Select the button below to accept and open your account. You will not need a code.
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td align="center" valign="top" style="background-color:#ffffff;padding:0 40px 30px;">
                                        <a href="{{ $link }}" style="display:inline-block;background:#245ee0;color:#ffffff;font-family:Helvetica,Arial,sans-serif;font-size:16px;font-weight:700;text-decoration:none;padding:14px 32px;border-radius:12px;">Accept invitation</a>
                                    </td>
                                </tr>
                                <tr>
                                    <td align="left" valign="top" style="background-color:#ffffff;padding:0 40px 40px;">
                                        <span style="font-size:14px;line-height:22px;font-family:Helvetica,Arial,sans-serif;color:#667085;display:block;">
                                            This link works once and expires in {{ $validDays }} days. If you were not expecting this, you can ignore this email and nothing will happen.
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </td>
                </tr>
            </tbody>
        </table>
    </center>
</div>
