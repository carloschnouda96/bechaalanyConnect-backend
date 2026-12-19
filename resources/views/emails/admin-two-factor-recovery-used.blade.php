<h2>Hello {{ $admin->name }},</h2>
<b>A recovery code was used to sign in to your CMS admin account. All your other sessions were ended. Generate new recovery codes from My Profile > Two-factor security.</b><br>
<br>
Time: {{ $at }} (UTC) &middot; IP: {{ $ip }}<br>
If this was not you, tell a super admin and change your password now.
