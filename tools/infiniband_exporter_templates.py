#!/usr/bin/env python3
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
"""Build explicit opt-in local InfiniBand HCA templates from verified sysfs units."""
import json


def build_infiniband_exporter_templates(context):
    definitions = json.loads((context['ROOT'] / 'resource/telemetry/infiniband_profiles.json').read_text())
    queries = {}
    for key, definition in definitions.items():
        metrics = [(field, 0, fact['unit'], 3 if fact['rrd_type'] == 'DERIVE' else 1,
                    fact['min'], 'U' if fact['max'] is None else fact['max'])
                   for field, fact in definition['fields'].items()]
        queries[key] = context['make_query']('infiniband_exporter_' + key, definition['name'],
                                              'resource/script_server/infiniband_' + key + '.xml',
                                              metrics, True, '|host_description| - |query_name|')
    return queries
