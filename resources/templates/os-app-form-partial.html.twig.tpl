{#
 # The form that adds one {{itemLabel}} ({{formClass}}). Its fields come from
 # the action, so the controls, their rules and the server's cast never disagree.
 #}
{% set _fields %}
    {% for field in ui_form_fields('{{actionName}}') %}
        {{ component('platform.field', ui_field_props(field)) }}
    {% endfor %}
{% endset %}
{{ component('platform.form', {
    title: {{formTitle}},
    showStatus: true,
    showSubmit: true,
    statusInitialMessage: '',
    autoFields: true,
    submitAction: '{{actionName}}',
    submitText: 'Add',
}, {content: _fields}) }}
