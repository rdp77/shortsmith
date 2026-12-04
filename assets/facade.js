(function () {
	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.shortsmith-video__play');
		if (!btn) { return; }
		var box = btn.closest('.shortsmith-video');
		var id = box && box.getAttribute('data-id');
		if (!id) { return; }
		var f = document.createElement('iframe');
		f.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(id) + '?autoplay=1&rel=0&playsinline=1';
		f.allow = 'accelerometer; autoplay; encrypted-media; picture-in-picture';
		f.allowFullscreen = true;
		f.title = 'YouTube Shorts';
		box.replaceChildren(f);
	});
})();
