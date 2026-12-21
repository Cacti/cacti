#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""Build physical GPU exporter queries using branch-native dependencies."""
import json
import xml.etree.ElementTree as ET


def build_gpu_exporter_templates(context):
    root = context['ROOT']
    put = context['put']
    queries = {}
    definitions = json.loads((root / 'resource/telemetry/gpu_profiles.json').read_text())
    for key, definition in definitions.items():
        xml = ET.Element('interface')
        for field, value in [('name', definition['name']), ('script_path', '|path_cacti|/scripts/ss_gpu_exporter.php'),
                             ('script_function', 'ss_gpu_exporter'), ('script_server', 'php'),
                             ('arg_prepend', '|host_id| ' + key), ('arg_index', 'index'), ('arg_query', 'query'),
                             ('arg_get', 'get'), ('arg_num_indexes', 'num_indexes'), ('output_delimiter', '!'),
                             ('index_order', 'uuid:index'), ('index_order_type', 'alphabetic'),
                             ('index_title_format', '|chosen_order_field|')]:
            put(xml, field, value)
        fields = put(xml, 'fields')
        field_definitions = [(field, 'input', field) for field in definition['metadata_fields']]
        field_definitions += [(field + 'Sample', 'input', field) for field in definition['fields']]
        field_definitions += [(field, 'output', field) for field in definition['fields']]
        for name, direction, query_name in field_definitions:
            node = put(fields, name)
            for field, value in [('name', name), ('direction', direction), ('query_name', query_name)]:
                put(node, field, value)
        path = 'resource/script_server/gpu_exporter_' + key + '.xml'
        ET.indent(xml, space='\t')
        (root / path).write_bytes(ET.tostring(xml, encoding='utf-8') + b'\n')
        metrics = [(field, 0, fact['unit'], 3 if fact['rrd_type'] == 'DERIVE' else 1,
                    fact['min'], 'U' if fact['max'] is None else fact['max'])
                   for field, fact in definition['fields'].items()]
        queries[key] = context['make_query']('gpu_exporter_' + key, definition['name'], path, metrics, True,
                                            '|host_description| - |query_name| - |query_uuid|')
    return queries
