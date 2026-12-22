{{-- Recovery codes with Copy and Download, shared by first enrolment and Profile > Two-factor security. --}}
<ul class="list-unstyled mb-3 mt-2" id="bc-recovery-codes" style="font-family:monospace;columns:2">
	@foreach ($codes as $c)<li>{{ $c }}</li>@endforeach
</ul>
<div class="mb-2" style="display:flex;gap:8px;max-width:420px">
	<button type="button" class="btn btn-outline-primary btn-sm" id="bc-codes-copy"><i class="fa fa-copy mr-1" aria-hidden="true"></i><span>Copy</span></button>
	<button type="button" class="btn btn-outline-primary btn-sm" id="bc-codes-download"><i class="fa fa-download mr-1" aria-hidden="true"></i><span>Download .txt</span></button>
</div>
<p class="small mb-0" id="bc-codes-status" role="status" aria-live="polite" style="min-height:1.4em"></p>
<script>
(function () {
	var codes = Array.prototype.map.call(document.querySelectorAll('#bc-recovery-codes li'), function (li) { return li.textContent.trim(); }).join('\n');
	var status = document.getElementById('bc-codes-status');

	// navigator.clipboard is missing on plain http and can be refused.
	function legacyCopy() {
		var box = document.createElement('textarea');
		box.value = codes;
		box.style.position = 'fixed';
		box.style.opacity = '0';
		document.body.appendChild(box);
		box.select();
		var ok = false;
		try { ok = document.execCommand('copy'); } catch (e) {}
		box.remove();
		return ok;
	}
	function report(ok) { status.textContent = ok ? 'Copied. Paste them somewhere safe.' : 'Could not copy. Select the codes and copy them by hand.'; }

	document.getElementById('bc-codes-copy').addEventListener('click', function () {
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(codes).then(function () { report(true); }, function () { report(legacyCopy()); });
		} else {
			report(legacyCopy());
		}
	});

	document.getElementById('bc-codes-download').addEventListener('click', function () {
		var text = 'Bechaalany Connect CMS recovery codes\nEach code works once.\n\n' + codes + '\n';
		var link = document.createElement('a');
		link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
		link.download = 'bechaalany-cms-recovery-codes.txt';
		document.body.appendChild(link);
		link.click();
		link.remove();
		setTimeout(function () { URL.revokeObjectURL(link.href); }, 1000);
		status.textContent = 'Downloaded. Keep the file somewhere safe.';
	});
})();
</script>
