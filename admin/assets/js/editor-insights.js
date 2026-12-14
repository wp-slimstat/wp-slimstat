/* SlimStat editor insights. @license GPL-2.0-or-later */
(function (wp, config) {
	'use strict';
	if (!wp || !config) return;
	var el = wp.element.createElement;
	var slots = wp.editor && wp.editor.PluginDocumentSettingPanel ? wp.editor : wp.editPost;
	if (!slots || !slots.PluginDocumentSettingPanel) return;
	function Content(props) {
		var ref = wp.element.useRef(null);
		wp.element.useEffect(function () {
			document.dispatchEvent(new Event('slimstat:insights-mounted'));
			var panel = ref.current.querySelector('.slimstat-insight');
			return function () { if (panel) panel.dispatchEvent(new Event('slimstat:insight-unmount')); };
		}, [props.revision]);
		return el('div', {key: props.revision, ref: ref, dangerouslySetInnerHTML: {__html: config.html}});
	}
	function Panels() {
		var status = wp.data.useSelect(function (select) {
			return select('core/editor').getCurrentPost().status;
		}, []);
		var savedUrl = wp.data.useSelect(function (select) {
			return select('core/editor').getCurrentPost().link || '';
		}, []);

		return el(wp.element.Fragment, null,
			el(slots.PluginDocumentSettingPanel, {name: 'slimstat-post-insights', title: config.title}, el(Content, {revision: status + '|' + savedUrl})),
			!config.published && status === 'publish' && slots.PluginPostPublishPanel ? el(slots.PluginPostPublishPanel, null, el('a', {href: config.liveUrl}, config.publishLabel)) : null
		);
	}
	wp.plugins.registerPlugin('slimstat-post-insights', {render: Panels});
}(window.wp, window.slimstatEditorInsights));
