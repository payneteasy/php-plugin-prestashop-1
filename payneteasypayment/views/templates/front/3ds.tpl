{**
 * @author    Payneteasy
 * @copyright 2007-2026 Payneteasy
 * @license   Property of Payneteasy
 *}

	<div class="text-xs-center">
			<h3 id="ticker">{$pne_wait_text|escape:'html':'UTF-8'}</h3>
	</div>
	<script>
		let t_el = document.getElementById("ticker")
		let t_s = t_el.textContent.trim()
		let t_pos = 1
		let t_iv = setInterval(ticker, 100)
		// the counter of the reloads belongs to the order; it is removed when the customer leaves the waiting page
		let t_key = "pne_wait_" + {$pne_wait_order|intval}
		let t_reload = false
		window.addEventListener("pagehide", function () {
			if (!t_reload)
				sessionStorage.removeItem(t_key)
		})
		function ticker() {
			let u = document.createElement("span")
			u.style.textDecoration = "underline"
			u.textContent = t_s.slice(0, t_pos)
			t_el.textContent = ""
			t_el.appendChild(u)
			t_el.appendChild(document.createTextNode(t_s.slice(t_pos)))
			if (++t_pos == t_s.length + 1) {
				clearInterval(t_iv)
				// the page asks again by GET (a reload would send the POST of the gateway again), not more than 40 times
				let n = parseInt(sessionStorage.getItem(t_key) || "0") + 1
				sessionStorage.setItem(t_key, n)
				if (n > 40) {
					sessionStorage.removeItem(t_key)
					t_el.innerHTML = {$pne_wait_over nofilter}
				}
				else {
					t_reload = true
					location.replace(location.href)
				}
			}
		}
	</script>
