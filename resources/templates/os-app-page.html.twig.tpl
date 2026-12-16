{#
 # The {{appTitle}} window: a form that adds one {{itemLabel}}, and a live grid
 # of the signed-in person's {{itemsLabel}}. Both work by clicks; nothing here
 # needs the assistant, and the page carries no script of its own.
 #}
{% extends '@project-layouts-Os/layouts/window.html.twig' %}

{% block title %}{{ {{appTitleTwig}} }}{% endblock %}

{% block main %}
    {{ ui_page_sse_session_meta() }}
    {% include '@project-layouts-{{module}}/partials/{{formPartial}}.html.twig' %}
    {{ component('platform.grid', {endpoint: '{{feedPath}}', urlState: '{{urlState}}', emptyMessage: {{emptyMessage}}}) }}
{% endblock %}
