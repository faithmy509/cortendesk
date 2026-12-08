#!/usr/bin/env python3
"""Export data (not schema) from an OurDesk SQLite file into MySQL INSERTs.

The MySQL schema is created by Laravel migrations when the container first
boots against MySQL. This script only moves rows, so SQLite-vs-MySQL DDL
differences never matter. The `migrations` table is skipped on purpose: it is
already written by that first boot.

Usage: python3 sqlite-to-mysql-dump.py <sqlite-file> <output.sql>
"""

import sqlite3
import sys


def literal(value):
    if value is None:
        return 'NULL'
    if isinstance(value, bytes):
        return "X'" + value.hex() + "'"
    if isinstance(value, bool):
        return '1' if value else '0'
    if isinstance(value, (int, float)):
        return str(value)
    text = str(value)
    text = (text.replace('\\', '\\\\').replace("'", "\\'")
                .replace('\n', '\\n').replace('\r', '\\r').replace('\0', '\\0'))
    return "'" + text + "'"


def main():
    if len(sys.argv) != 3:
        sys.exit('Usage: sqlite-to-mysql-dump.py <sqlite-file> <output.sql>')

    src, out = sys.argv[1], sys.argv[2]
    conn = sqlite3.connect(f'file:{src}?mode=ro', uri=True)
    tables = [row[0] for row in conn.execute(
        "SELECT name FROM sqlite_master "
        "WHERE type='table' AND name NOT LIKE 'sqlite_%' AND name != 'migrations' "
        "ORDER BY name"
    )]

    total = 0
    with open(out, 'w', encoding='utf-8') as handle:
        handle.write('SET FOREIGN_KEY_CHECKS=0;\n')
        handle.write("SET SESSION sql_mode='';\n")
        for table in tables:
            cur = conn.execute(f'SELECT * FROM "{table}"')
            columns = [description[0] for description in cur.description]
            if not columns:
                continue
            column_sql = ', '.join(f'`{column}`' for column in columns)
            batch = []
            count = 0
            for row in cur:
                batch.append('(' + ','.join(literal(value) for value in row) + ')')
                count += 1
                if len(batch) >= 200:
                    handle.write(
                        f'REPLACE INTO `{table}` ({column_sql}) VALUES '
                        + ','.join(batch) + ';\n'
                    )
                    batch = []
            if batch:
                handle.write(
                    f'REPLACE INTO `{table}` ({column_sql}) VALUES '
                    + ','.join(batch) + ';\n'
                )
            print(f'  {table}: {count} rows')
            total += count
        handle.write('SET FOREIGN_KEY_CHECKS=1;\n')

    conn.close()
    print(f'Exported {total} rows from {len(tables)} tables')


if __name__ == '__main__':
    main()
