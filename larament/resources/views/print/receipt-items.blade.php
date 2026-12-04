<!DOCTYPE html>
<html lang="ar" dir="rtl">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt Items</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            color: black;
        }

        body {
            font-family: "Droid Sans Arabic", serif;
            direction: rtl;
            font-size: 22px;
            font-weight: bold;
            line-height: 1.4;
            color: black;
            background: white;
            padding-left: 20px;
            padding-right: 20px;
            width: 572px;
            direction: rtl;
        }

        .receipt {
            width: 100%;
            /* space-y: 16px; */
        }

        .receipt>* {
            /* margin-bottom: 16px; */
        }

        table {
            width: 100%;
            border-collapse: collapse;
            border: 2px solid black;
            /* margin: 16px 0; */
        }

        th,
        td {
            border: 1px solid black;
            padding: 8px;
            text-align: center;
            word-break: normal;
            font-size: 20px;
        }

        th {
            background-color: #f0f0f0;
            font-weight: bold;
        }

        .product-cell {
            text-align: right;
            width: 150px;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }

        .number-cell {
            font-size: 20px;
            white-space: nowrap;
        }
    </style>
</head>

<body>
    <div class="receipt">
        @include('print.receipt-lines-table')
    </div>
</body>

</html>
