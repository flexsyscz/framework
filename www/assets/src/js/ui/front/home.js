export default function () {
	document.querySelectorAll('pre.home-code').forEach((pre) => {
		const button = document.createElement('button')
		button.type = 'button'
		button.className = 'btn btn-sm btn-light home-copy'
		button.title = 'Copy'
		button.innerHTML = '<i class="bi bi-clipboard"></i>'
		button.addEventListener('click', () => {
			navigator.clipboard.writeText(pre.innerText.trim()).then(() => {
				button.innerHTML = '<i class="bi bi-check2"></i>'
				setTimeout(() => button.innerHTML = '<i class="bi bi-clipboard"></i>', 1500)
			})
		})
		pre.appendChild(button)
	})
}
