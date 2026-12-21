#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""Build branch-native exporter queries and paired-source rate graphs."""
import copy
import json
import xml.etree.ElementTree as ET


def build_host_exporter_templates(context):
    root = context['ROOT']
    identity = context['identity']
    put = context['put']
    clone = context['clone']
    named = context['named']
    make_query = context['make_query']
    new = context['NEW']
    definitions = json.loads((root / 'resource/telemetry/host_profiles.json').read_text())
    queries = {}

    def cdef(key, name, rpn):
        definition = ET.Element(identity('05', key))
        put(definition, 'name', name)
        items = put(definition, 'items')
        # cdef_items.value is VARCHAR150 on both branches. Store one RPN token
        # per item so native import never truncates a complete expression.
        for sequence, token in enumerate(rpn.split(','), 1):
            item = put(items, identity('14', key + ':token:' + str(sequence)))
            for field, value in [('sequence', sequence), ('type', 6), ('value', token)]:
                put(item, field, value)
        new[definition.tag] = definition
        return definition.tag

    hidden = cdef('exporter_helper_zero', 'Exporter - Hide Helper Source', 'CURRENT_DATA_SOURCE,0,*')
    count = 'COUNT_ALL_DS_NODUPS,2,EQ'
    denominator = 'ALL_DATA_SOURCES_NODUPS,CURRENT_DATA_SOURCE,-'
    denominator_positive = denominator + ',0,GT'
    latency = cdef('exporter_latency', 'Exporter - Average Service Time in Milliseconds',
                   count + ',' + denominator_positive + ',*,CURRENT_DATA_SOURCE,' + denominator + ',/,1000,*,UNKN,IF')
    cpu = cdef('exporter_cpu_utilization', 'Exporter - Host CPU Utilization',
               count + ',' + denominator_positive + ',*,1,CURRENT_DATA_SOURCE,1,MIN,-,100,*,UNKN,IF')

    for key, definition in definitions.items():
        xml = ET.Element('interface')
        for field, value in [('name', definition['query_name']), ('script_path', '|path_cacti|/scripts/ss_host_exporter.php'),
                             ('script_function', 'ss_host_exporter'), ('script_server', 'php'),
                             ('arg_prepend', '|host_id| ' + key), ('arg_index', 'index'), ('arg_query', 'query'),
                             ('arg_get', 'get'), ('arg_num_indexes', 'num_indexes'), ('output_delimiter', '!'),
                             ('index_order', 'identity:index'), ('index_order_type', 'alphabetic'),
                             ('index_title_format', '|chosen_order_field|')]:
            put(xml, field, value)
        fields = put(xml, 'fields')
        field_definitions = [(field, 'input', field) for field in ['index', 'name', 'identity']]
        field_definitions += [(field + 'Sample', 'input', field) for field in definition['fields']]
        field_definitions += [(field, 'output', field) for field in definition['fields']]
        for name, direction, query_name in field_definitions:
            node = put(fields, name)
            for field, value in [('name', name), ('direction', direction), ('query_name', query_name)]:
                put(node, field, value)
        path = 'resource/script_server/' + key + '.xml'
        ET.indent(xml, space='\t')
        (root / path).write_bytes(ET.tostring(xml, encoding='utf-8') + b'\n')
        metrics = [(field, 0, fact['unit'], {'DERIVE': 3, 'DDERIVE': 7, 'GAUGE': 1}[fact['rrd_type']], fact['min'], 'U' if fact['max'] is None else fact['max'])
                   for field, fact in definition['fields'].items()]
        query_key = 'host_exporter_' + key + '_fractional_v1'
        suffixes = {field: ' (Fractional)' for field, fact in definition['fields'].items() if fact['rrd_type'] == 'DDERIVE'}
        query_tag = make_query(query_key, definition['name'], path, metrics, True, '|host_description| - |query_name|', metric_name_suffixes=suffixes)
        queries[key] = query_tag
        query = new[query_tag]
        put(query, 'name', definition['query_name'])
        put(query, 'description', definition['query_name'])
        associations = {item.findtext('./rrd/item_000/snmp_field_name'): item for item in query.find('graphs')}
        for pair in definition.get('custom_graphs', []):
            name = definition['name'] + ' - ' + pair['key'] + ' (Fractional)'
            numerator = associations[pair['numerator']].find('./rrd/item_000')
            denominator_item = associations[pair['denominator']].find('./rrd/item_000')
            refs = [numerator, denominator_item]
            graph = clone(named('00', 'Device - Polling Time'), name)
            put(graph, 'test_source', 'on')
            put(graph.find('graph'), 'title', '|host_description| - |query_name| - ' + pair['key'])
            put(graph.find('graph'), 'vertical_label', pair['unit'])
            put(graph.find('graph'), 'upper_limit', '')
            put(graph.find('graph'), 'unit_exponent_value', 0)
            original = copy.deepcopy(next(iter(graph.find('items'))))
            graph.find('items').clear()
            graph.find('inputs').clear()
            graph_items = []
            for number, (reference, graph_type, expression, alpha, legend) in enumerate([
                (numerator, 4, cpu if pair['key'] == 'cpu_utilization' else latency, 'FF', pair['unit'] + ':'),
                (denominator_item, 4, hidden, '00', ''),
                (numerator, 9, cpu if pair['key'] == 'cpu_utilization' else latency, 'FF', 'Average:'),
                (denominator_item, 9, '0', 'FF', 'Logical CPUs:' if pair['key'] == 'cpu_utilization' else 'Operations/sec:')
            ], 1):
                item = copy.deepcopy(original)
                item.tag = identity('10', name + ':item:' + str(number))
                for field, value in [('task_item_id', reference.findtext('data_template_rrd_id')), ('graph_type_id', graph_type),
                                     ('consolidation_function_id', 1), ('cdef_id', expression), ('alpha', alpha),
                                     ('color2_id', 0), ('alpha2', alpha), ('text_format', legend), ('legend', ''),
                                     ('hard_return', 'on' if number == 4 else ''), ('sequence', number)]:
                    put(item, field, value)
                graph.find('items').append(item)
                graph_items.append(item)
            for number, reference in enumerate(refs):
                graph_input = put(graph.find('inputs'), identity('09', name + ':input:' + str(number)))
                rrid = reference.findtext('data_template_rrd_id')
                for field, value in [('name', 'Data Source [' + reference.findtext('snmp_field_name') + ']'),
                                     ('description', ''), ('column_name', 'task_item_id'),
                                     ('items', '|'.join(identity('00', name + ':item:' + str(i + 1)) for i, item in enumerate(graph_items) if item.findtext('task_item_id') == rrid))]:
                    put(graph_input, field, value)
            association = put(query.find('graphs'), identity('11', query_key + ':' + pair['key']))
            for field, value in [('graph_template_id', graph.tag), ('name', name)]:
                put(association, field, value)
            rrd = put(association, 'rrd')
            for number, reference in enumerate(refs):
                relation = copy.deepcopy(reference)
                relation.tag = 'item_' + str(number).zfill(3)
                rrd.append(relation)
            put(association, 'sv_graph')
            put(association, 'sv_data_source')
            new[graph.tag] = graph
    return queries
