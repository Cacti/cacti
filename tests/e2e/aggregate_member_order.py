"""Exercise aggregate creation and rebuild through an authenticated Cacti installation."""


def check_aggregate_member_order(client, sql):
    # Use a dedicated template and two members whose graph items have identical sort keys.
    sql("""
        INSERT INTO graph_templates (id,name,test_source) VALUES (9100,'E2E aggregate','');
        INSERT INTO graph_templates_graph (graph_template_id,local_graph_id,title,height,width)
            VALUES (9100,0,'E2E template',120,500);
        INSERT INTO data_template (id,hash,name) VALUES (9100,'e2e-order-template','E2E data');
        INSERT INTO data_template_rrd (id,data_template_id,data_source_name,data_source_type_id)
            VALUES (9100,9100,'traffic',2);
        INSERT INTO graph_templates_item
            (id,graph_template_id,task_item_id,graph_type_id,color_id,consolidation_function_id,sequence)
            VALUES (9100,9100,9100,4,1,1,1);
    """)
    for member in (9101, 9102):
        sql(f"""
            INSERT INTO graph_local (id,host_id,graph_template_id) VALUES ({member},1,9100);
            INSERT INTO graph_templates_graph (local_graph_id,graph_template_id,title,title_cache)
                VALUES ({member},9100,'E2E member {member}','E2E member {member}');
            INSERT INTO data_local (id,data_template_id,host_id) VALUES ({member},9100,1);
            INSERT INTO data_template_rrd (id,local_data_id,local_data_template_rrd_id,data_template_id,data_source_name,data_source_type_id)
                VALUES ({member},{member},9100,9100,'traffic',2);
            INSERT INTO graph_templates_item (local_graph_id,graph_template_id,task_item_id,graph_type_id,color_id,text_format,sequence,consolidation_function_id)
                VALUES ({member},9100,{member},4,1,'E2E member {member}',1,1);
        """)

    title = 'E2E member order'
    client.request('/graphs.php')
    status, _ = client.request('/graphs.php', {
        'action': 'actions', 'drp_action': '9', '__csrf_magic': client.csrf,
        'selected_items': 'a:2:{i:0;i:9102;i:1;i:9101;}', 'title_format': title,
        'graph_template_id': '9100', 'item_no': '1', 'aggregate_graph_type': '0',
        'aggregate_total': '1', 'aggregate_total_type': '2', 'aggregate_order_type': '2',
    })
    assert status == 302, f'Aggregate creation returned {status}'
    graph_id = int(sql("SELECT local_graph_id FROM aggregate_graphs WHERE title_format='E2E member order'"))

    def member_items():
        return sql(f"SELECT task_item_id FROM graph_templates_item WHERE local_graph_id={graph_id} AND task_item_id IN (9101,9102) ORDER BY sequence").splitlines()

    assert member_items() == ['9102', '9101'], 'Creation lost the selected member order'
    for order, expected in [('3', ['9101', '9102']), ('2', ['9102', '9101'])]:
        status, _ = client.request(f'/aggregate_graphs.php?action=edit&id={graph_id}')
        assert status == 200
        status, _ = client.request('/aggregate_graphs.php', {
            'action': 'save', '__csrf_magic': client.csrf, 'save_component_graph': '1',
            'id': str(graph_id), 'local_graph_id': str(graph_id), 'graph_template_id': '9100',
            'title_format': title, 'total': '1', 'total_type': '2', 'graph_type': '0',
            'order_type': order, 'agg_color_9100': '0',
        })
        assert status == 302, f'Aggregate save returned {status}'
        assert member_items() == expected, f'Wrong persisted order for mode {order}'

    original = sql("SELECT local_graph_id, task_item_id FROM graph_templates_item WHERE local_graph_id IN (9101,9102) ORDER BY local_graph_id")
    assert original.splitlines() == ['9101\t9101', '9102\t9102'], 'Rebuild changed the original graphs'
