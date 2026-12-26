<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <style>
        body {
            font-family: cairo, sans-serif;
            direction: rtl;
            margin: 0;
            padding: 0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            direction: rtl;
        }

        th,
        td {
            border: 0.5mm solid #000000;
            padding: 0.5mm 1mm;
            text-align: center;
            vertical-align: middle;
            font-weight: bold;
        }

        tr {
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .header-cell {
            background-color: #F8CBAD;
            font-size: 13pt;
        }

        .data-cell {
            background-color: #FFFFFF;
            font-size: 11pt;
        }

        .total-label,
        .total-value {
            padding-bottom: 2.2mm;
        }

        .total-label {
            background-color: #87CEEB;
            font-size: 17pt;
        }

        .total-value {
            background-color: #B5E6A2;
            font-size: 15pt;
        }
    </style>
</head>
<body>
    <table>
        <thead>
            <tr>
                <th class="header-cell" style="width: 21%;">المستخدم</th>
                <th class="header-cell" style="width: 26%;">اسم الصنف</th>
                <th class="header-cell" style="width: 23%;">الكمية المحذوفة</th>
                <th class="header-cell" style="width: 30%;">قيمة المحذوف (ج.م)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td class="data-cell">{{ $row['user_name'] }}</td>
                    <td class="data-cell">{{ $row['item_name'] }}</td>
                    <td class="data-cell">{{ $row['removed_quantity'] }}</td>
                    <td class="data-cell">{{ $row['removed_value'] }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="3" class="total-label">الإجمالي</td>
                <td class="total-value">{{ $total }}</td>
            </tr>
        </tbody>
    </table>
</body>
</html>
