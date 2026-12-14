{**
 * @author    Payneteasy
 * @copyright 2007-2026 Payneteasy
 * @license   Property of Payneteasy
 *}

	<div class="text-xs-center">
			<h3 id="ticker">{l s='You will be redirected to transaction confirmation page' mod='payneteasypayment'}</h3>
	</div>
	<script>
		let t_el = document.getElementById("ticker")
		let t_s = t_el.innerHTML.trim()
		let t_pos = 1
		let t_iv = setInterval(ticker, 100)
		function ticker() {
			t_el.innerHTML = "<span style=\'text-decoration:underline\'>" + t_s.slice(0, t_pos) + '</span>' + t_s.slice(t_pos)
			if (++t_pos == t_s.length + 1) {
				clearInterval(t_iv)
				// the page asks again by GET (a reload would send the POST of the gateway again), not more than 40 times
				let n = parseInt(sessionStorage.getItem("pne_wait") || "0") + 1
				sessionStorage.setItem("pne_wait", n)
				if (n > 40) {
					sessionStorage.removeItem("pne_wait")
					t_el.innerHTML = {$pne_wait_over nofilter}
				}
				else
					location.replace(location.href)
			}
		}
	</script>

